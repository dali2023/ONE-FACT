<?php

namespace App\Controller;

use App\Entity\Carrier;
use App\Entity\CommercialDocument;
use App\Entity\Shipment;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\PermissionService;
use App\Service\ShipmentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Préparation et expédition des commandes, transporteurs. */
class ShipmentController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly ShipmentService $shipments,
        private readonly \App\Service\LocationService $locations,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/ventes/expeditions', name: 'app_shipments', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $status = (string) $request->query->get('status', '');
        $criteria = ['company' => $this->company()];
        if (isset(Shipment::STATUSES[$status])) {
            $criteria['status'] = $status;
        }
        $rows = $this->em->getRepository(Shipment::class)->findBy($criteria, ['id' => 'DESC'], 200);

        return $this->renderPage('shipment/index.html.twig', ['rows' => $rows, 'status' => $status, 'statuses' => Shipment::STATUSES], 'sales_shipments');
    }

    #[Route('/ventes/expeditions/creer/{orderId}', name: 'app_shipment_create', methods: ['POST'], requirements: ['orderId' => '\d+'])]
    public function create(Request $request, int $orderId): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $order = $this->em->getRepository(CommercialDocument::class)->find($orderId);
        if (!$order || $order->company?->id !== $this->company()->id || $order->type !== 'order') {
            throw new NotFoundHttpException('Commande introuvable.');
        }
        try {
            $s = $this->shipments->create($order, $this->currentUser());
            $this->addFlash('success', sprintf('Bon de préparation %s créé.', $s->number));

            return $this->redirectToRoute('app_shipment_show', ['id' => $s->id]);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_document_show', ['id' => $orderId]);
        }
    }

    #[Route('/ventes/expeditions/{id}', name: 'app_shipment_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        $this->denyPerm('stock.view');
        $s = $this->find($id);
        $where = [];
        foreach ($s->lines as $l) {
            $ol = $l->orderLine;
            if ($ol->product && $s->order->warehouse) {
                $locs = $this->locations->locationsFor($ol->product, $ol->variant, $s->order->warehouse);
                $where[$l->id] = implode(', ', array_map(static fn ($c, $q) => sprintf('%s (%s)', $c, rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.')), array_keys($locs), $locs));
            }
        }

        return $this->renderPage('shipment/show.html.twig', [
            's' => $s, 'where' => $where,
            'carriers' => $this->em->getRepository(Carrier::class)->findBy(['company' => $this->company(), 'active' => true], ['name' => 'ASC']),
            'canManage' => $this->permissions->can($this->currentUser(), 'stock.manage'),
            'trackingLink' => $s->carrier?->trackingLink($s->trackingNumber),
        ], 'sales_shipments');
    }

    #[Route('/ventes/expeditions/{id}/action/{action}', name: 'app_shipment_action', methods: ['POST'], requirements: ['id' => '\d+', 'action' => 'pick|package|unpackage|packed|ship|deliver|cancel'])]
    public function action(Request $request, int $id, string $action): Response
    {
        $this->denyPerm('stock.manage');
        $this->checkCsrf($request);
        $s = $this->find($id);
        $b = $request->request;
        $f = static fn (mixed $v) => (float) str_replace([',', ' '], ['.', ''], (string) $v);
        try {
            switch ($action) {
                case 'pick':
                    $this->shipments->pick($s, (array) $b->all('picked'));
                    $this->addFlash('success', 'Prélèvement enregistré.');
                    break;
                case 'package':
                    $this->shipments->addPackage($s, (string) $b->get('reference'), $f($b->get('weight')), $b->get('dimensions'), $b->get('content'));
                    break;
                case 'unpackage':
                    $this->shipments->removePackage($s, (int) $b->get('package_id'));
                    break;
                case 'packed':
                    $this->shipments->markPacked($s);
                    $this->addFlash('success', 'Colisage clôturé.');
                    break;
                case 'ship':
                    $this->shipments->ship($s, $this->currentUser(), (int) $b->get('carrier_id') ?: null, $b->get('tracking'));
                    $this->addFlash('success', sprintf('Expédié — bon de livraison %s validé.', $s->deliveryNote->number));
                    break;
                case 'deliver':
                    $this->shipments->deliver($s, $b->get('signed_by'), $b->get('proof_note'), $this->storeProof($request, $s));
                    $this->addFlash('success', 'Livraison confirmée.');
                    break;
                case 'cancel':
                    $this->shipments->cancel($s);
                    $this->addFlash('success', 'Préparation annulée.');
                    break;
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_shipment_show', ['id' => $id]);
    }

    #[Route('/ventes/expeditions/{id}/preuve', name: 'app_shipment_proof', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function proof(int $id): Response
    {
        $this->denyPerm('stock.view');
        $s = $this->find($id);
        $path = $this->proofDir().'/'.basename((string) $s->proofFile);
        if (!$s->proofFile || !is_file($path)) {
            throw new NotFoundHttpException('Aucune preuve jointe.');
        }

        return new BinaryFileResponse($path);
    }

    #[Route('/ventes/transporteurs', name: 'app_carriers', methods: ['GET', 'POST'])]
    public function carriers(Request $request): Response
    {
        $this->denyPerm('stock.view');
        $canManage = $this->permissions->can($this->currentUser(), 'stock.manage');
        if ($request->isMethod('POST')) {
            $this->denyPerm('stock.manage');
            $this->checkCsrf($request);
            $b = $request->request;
            $name = trim((string) $b->get('name'));
            $url = trim((string) $b->get('tracking_url'));
            if ($name === '') {
                $this->addFlash('error', 'Le nom du transporteur est obligatoire.');
            } elseif ($url !== '' && !preg_match('#^https?://#i', $url)) {
                $this->addFlash('error', 'Le modèle d’URL de suivi doit commencer par http(s)://.');
            } else {
                $c = ($id = (int) $b->get('id')) ? $this->em->getRepository(Carrier::class)->findOneBy(['id' => $id, 'company' => $this->company()]) : null;
                $c ??= (new Carrier());
                $c->company = $this->company();
                $c->name = mb_substr($name, 0, 120);
                $c->trackingUrl = $url !== '' ? mb_substr($url, 0, 255) : null;
                $c->active = $b->getBoolean('active', true);
                $this->em->persist($c);
                $this->em->flush();
                $this->addFlash('success', 'Transporteur enregistré.');
            }

            return $this->redirectToRoute('app_carriers');
        }

        return $this->renderPage('shipment/carriers.html.twig', [
            'rows' => $this->em->getRepository(Carrier::class)->findBy(['company' => $this->company()], ['name' => 'ASC']), 'canManage' => $canManage,
        ], 'sales_shipments');
    }

    private function proofDir(): string
    {
        return $this->getParameter('kernel.project_dir').'/var/proofs';
    }

    private function storeProof(Request $request, Shipment $s): ?string
    {
        $file = $request->files->get('proof');
        if (!$file) {
            return null;
        }
        $ext = strtolower((string) $file->guessExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf', 'webp'], true) || $file->getSize() > 5 * 1024 * 1024) {
            throw new \DomainException('Preuve : image ou PDF de 5 Mo maximum.');
        }
        @mkdir($this->proofDir(), 0775, true);
        $name = sprintf('%d-%s.%s', $s->id, bin2hex(random_bytes(6)), $ext);
        $file->move($this->proofDir(), $name);

        return $name;
    }

    private function find(int $id): Shipment
    {
        $s = $this->em->getRepository(Shipment::class)->find($id);
        if (!$s || $s->company?->id !== $this->company()->id) {
            throw new NotFoundHttpException('Expédition introuvable.');
        }

        return $s;
    }
}
