<?php

namespace App\Controller;

use App\Entity\Notification;
use App\Entity\User;
use App\Service\AccessService;
use App\Service\AuditService;
use App\Service\NotificationService;
use App\Service\PermissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Centre de notifications : alertes, tâches, messagerie interne. */
class NotificationController extends BaseController
{
    public function __construct(
        EntityManagerInterface $em,
        PermissionService $permissions,
        AccessService $access,
        AuditService $audit,
        private readonly NotificationService $notifications,
    ) {
        parent::__construct($em, $permissions, $access, $audit);
    }

    #[Route('/notifications', name: 'app_notifications', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyPerm('dashboard.view');
        $user = $this->currentUser();
        $filter = (string) $request->query->get('filter', 'unread');
        $type = (string) $request->query->get('type', '');
        $qb = $this->em->createQueryBuilder()->select('n')->from(Notification::class, 'n')
            ->andWhere('n.recipient = :u')->setParameter('u', $user)->orderBy('n.id', 'DESC')->setMaxResults(200);
        if ($filter !== 'all') {
            $filter = 'unread';
            $qb->andWhere('n.readAt IS NULL');
        }
        if (isset(Notification::TYPES[$type])) {
            $qb->andWhere('n.type = :t')->setParameter('t', $type);
        } else {
            $type = '';
        }

        return $this->renderPage('notification/index.html.twig', [
            'rows' => $qb->getQuery()->getResult(),
            'filter' => $filter,
            'type' => $type,
            'unread' => $this->notifications->unreadCount($user),
            'types' => Notification::TYPES,
        ], 'notifications');
    }

    #[Route('/notifications/count', name: 'app_notifications_count', methods: ['GET'])]
    public function count(): JsonResponse
    {
        return new JsonResponse(['unread' => $this->notifications->unreadCount($this->currentUser())]);
    }

    #[Route('/notifications/tout-lire', name: 'app_notifications_read_all', methods: ['POST'])]
    public function readAll(Request $request): Response
    {
        $this->checkCsrf($request);
        $n = $this->notifications->markAllRead($this->currentUser());
        $this->addFlash('success', sprintf('%d notification(s) marquée(s) comme lues.', $n));

        return $this->redirectToRoute('app_notifications');
    }

    /** Marque lue puis ouvre la cible de la notification. */
    #[Route('/notifications/{id}/ouvrir', name: 'app_notification_open', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function open(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $n = $this->own($id);
        $this->notifications->markRead($n);
        $url = (string) $n->url;

        return $this->redirect(str_starts_with($url, '/') && !str_starts_with($url, '//') ? $url : $this->generateUrl('app_notifications'));
    }

    #[Route('/notifications/{id}/lue', name: 'app_notification_read', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function read(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $this->notifications->markRead($this->own($id));

        return $this->redirectToRoute('app_notifications', ['filter' => (string) $request->request->get('filter', 'unread')]);
    }

    #[Route('/notifications/{id}/supprimer', name: 'app_notification_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, int $id): Response
    {
        $this->checkCsrf($request);
        $this->em->remove($this->own($id));
        $this->em->flush();

        return $this->redirectToRoute('app_notifications', ['filter' => (string) $request->request->get('filter', 'unread')]);
    }

    /** Messagerie interne : message adressé à un ou plusieurs collègues de la société. */
    #[Route('/notifications/message', name: 'app_notification_message', methods: ['GET', 'POST'])]
    public function message(Request $request): Response
    {
        $this->denyPerm('dashboard.view');
        $company = $this->company();
        $user = $this->currentUser();
        $colleagues = array_values(array_filter($this->notifications->companyUsers($company), static fn (User $u) => $u->id !== $user->id));
        $selected = array_map('intval', (array) ($request->request->all()['to'] ?? ($request->query->get('to') ? [$request->query->get('to')] : [])));
        $subject = trim((string) $request->request->get('subject', $request->query->get('subject', '')));
        $body = trim((string) $request->request->get('body', ''));

        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            $allowed = array_filter($colleagues, static fn (User $u) => in_array($u->id, $selected, true));
            if (!$allowed) {
                $this->addFlash('error', 'Choisissez au moins un destinataire.');
            } elseif ($subject === '' || $body === '') {
                $this->addFlash('error', 'L’objet et le message sont obligatoires.');
            } else {
                $this->notifications->notify($company, $allowed, 'message', $subject, $body, '/notifications/message?to='.$user->id.'&subject='.rawurlencode('Re: '.$subject), 'info', null, $user);
                $this->addFlash('success', sprintf('Message envoyé à %d destinataire(s).', count($allowed)));

                return $this->redirectToRoute('app_notifications');
            }
        }

        return $this->renderPage('notification/message.html.twig', [
            'colleagues' => $colleagues, 'selected' => $selected, 'subject' => $subject, 'body' => $body,
        ], 'notifications');
    }

    private function own(int $id): Notification
    {
        $n = $this->em->getRepository(Notification::class)->find($id);
        if (!$n || $n->recipient?->id !== $this->currentUser()->id) {
            throw new NotFoundHttpException('Notification introuvable.');
        }

        return $n;
    }
}
