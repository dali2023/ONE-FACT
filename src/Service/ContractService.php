<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\Contract;
use App\Entity\ContractLine;
use App\Entity\DocumentLine;
use App\Entity\Product;
use App\Entity\ThirdParty;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/** Contrats de facturation périodique : génération des factures échues (brouillon ou validées). */
class ContractService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberGenerator $numbers,
        private readonly DocumentService $documents,
        private readonly AuditService $audit,
    ) {
    }

    /** @param list<array{product_id?: ?int, designation?: string, quantity?: float, unit_price?: float, discount?: float, tax_rate?: float}> $lines */
    public function save(Company $company, User $user, ThirdParty $customer, array $data, array $lines, ?Contract $contract = null): Contract
    {
        if ($customer->company?->id !== $company->id || !$customer->isCustomer()) {
            throw new \DomainException('Le contrat doit être rattaché à un client.');
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new \DomainException('L’intitulé du contrat est obligatoire.');
        }
        $frequency = (string) ($data['frequency'] ?? '');
        if (!isset(Contract::FREQUENCIES[$frequency])) {
            throw new \DomainException('Périodicité invalide.');
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($data['start_date'] ?? '')) ?: throw new \DomainException('Date de début invalide.');
        $endRaw = trim((string) ($data['end_date'] ?? ''));
        $end = $endRaw !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $endRaw) ?: throw new \DomainException('Date de fin invalide.')) : null;
        if ($end && $end < $start) {
            throw new \DomainException('La date de fin précède la date de début.');
        }
        $clean = [];
        foreach ($lines as $l) {
            $qty = (float) ($l['quantity'] ?? 0);
            $designation = trim((string) ($l['designation'] ?? ''));
            if ($qty <= 0 && $designation === '' && empty($l['product_id'])) {
                continue;
            }
            if ($qty <= 0 || (float) ($l['unit_price'] ?? 0) < 0) {
                throw new \DomainException('Chaque ligne doit avoir une quantité positive et un prix valide.');
            }
            $clean[] = $l;
        }
        if (!$clean) {
            throw new \DomainException('Ajoutez au moins une ligne au contrat.');
        }

        $new = $contract === null;
        $contract ??= new Contract();
        if ($new) {
            $contract->company = $company;
            $contract->createdBy = $user;
            $contract->number = $this->numbers->generate($company, 'contract');
            $contract->nextInvoiceDate = $start;
            $this->em->persist($contract);
        } elseif ((int) $contract->invoicesGenerated === 0) {
            $contract->nextInvoiceDate = $start; // contrat jamais facturé : la date de début pilote la 1re échéance
        }
        $contract->customer = $customer;
        $contract->title = mb_substr($title, 0, 160);
        $contract->frequency = $frequency;
        $contract->startDate = $start;
        $contract->endDate = $end;
        $contract->paymentTerms = max(0, min(365, (int) ($data['payment_terms'] ?? 30)));
        $contract->autoValidate = !empty($data['auto_validate']);
        $contract->active = !isset($data['active']) || !empty($data['active']);
        $contract->notes = ($n = trim((string) ($data['notes'] ?? ''))) !== '' ? mb_substr($n, 0, 2000) : null;
        $contract->lines->clear();
        foreach ($clean as $l) {
            $line = new ContractLine();
            $line->contract = $contract;
            if (!empty($l['product_id'])) {
                $p = $this->em->getRepository(Product::class)->find((int) $l['product_id']);
                $line->product = $p && $p->company?->id === $company->id ? $p : null;
            }
            $line->designation = mb_substr(trim((string) ($l['designation'] ?? '')) ?: ($line->product?->name ?? 'Prestation'), 0, 255);
            $line->quantity = number_format((float) $l['quantity'], 3, '.', '');
            $line->unitPrice = number_format(max(0, (float) ($l['unit_price'] ?? ($line->product?->salePrice ?? 0))), 3, '.', '');
            $line->discountPercent = number_format(max(0, min(100, (float) ($l['discount'] ?? 0))), 2, '.', '');
            $line->taxRate = number_format(max(0, min(100, (float) ($l['tax_rate'] ?? ($line->product?->taxRate ?? $company->defaultTaxRate)))), 2, '.', '');
            $contract->lines->add($line);
        }
        $this->em->flush();
        $this->audit->log($new ? 'create' : 'update', 'contract', $contract->id, sprintf('Contrat %s « %s » %s', $contract->number, $contract->title, $new ? 'créé' : 'modifié'));

        return $contract;
    }

    public function advance(Contract $contract): void
    {
        $months = Contract::MONTHS[$contract->frequency] ?? 1;
        $anchorDay = (int) $contract->startDate->format('j');
        $next = $contract->nextInvoiceDate->modify('first day of this month')->modify("+{$months} months");
        $last = (int) $next->format('t');
        $contract->nextInvoiceDate = $next->setDate((int) $next->format('Y'), (int) $next->format('n'), min($anchorDay, $last));
    }

    /** Génère la facture de l'échéance courante du contrat (et avance la prochaine date). */
    public function invoiceNow(Contract $contract, User $user): CommercialDocument
    {
        if (!$contract->active) {
            throw new \DomainException('Contrat inactif.');
        }
        if ($contract->isExpired()) {
            throw new \DomainException('Le contrat est arrivé à échéance : plus de facture à générer.');
        }
        $company = $contract->company;
        $period = $contract->nextInvoiceDate;
        $date = new \DateTimeImmutable('today');
        $invoice = new CommercialDocument();
        $invoice->company = $company;
        $invoice->type = 'invoice';
        $invoice->number = $this->numbers->generate($company, 'invoice', $date);
        $invoice->status = 'draft';
        $invoice->thirdParty = $contract->customer;
        $invoice->owner = $user;
        $invoice->createdBy = $user;
        $invoice->contract = $contract;
        $invoice->issueDate = $date;
        $invoice->currency = $company->currency;
        $invoice->paymentTerms = $contract->paymentTerms;
        $invoice->dueDate = $date->modify('+'.$contract->paymentTerms.' days');
        $invoice->reference = $contract->number;
        $invoice->notes = sprintf('%s — échéance %s (%s)', $contract->title, $period->format('d/m/Y'), mb_strtolower($contract->getFrequencyLabel()));
        $pos = 0;
        foreach ($contract->lines as $cl) {
            $line = new DocumentLine();
            $line->product = $cl->product;
            $line->designation = $cl->designation.' — '.$period->format('m/Y');
            $line->quantity = $cl->quantity;
            $line->unit = $cl->product?->unit ?? 'u';
            $line->unitPrice = $cl->unitPrice;
            $line->discountPercent = $cl->discountPercent;
            $line->taxRate = $cl->taxRate;
            $line->position = $pos++;
            $line->calculate();
            $invoice->addLine($line);
        }
        $invoice->recalculate();
        $this->em->persist($invoice);
        $contract->lastInvoicedAt = new \DateTimeImmutable();
        ++$contract->invoicesGenerated;
        $this->advance($contract);
        $this->em->flush();
        $this->audit->log('create', 'contract', $contract->id, sprintf('Facture %s générée pour le contrat %s (échéance %s)', $invoice->number, $contract->number, $period->format('d/m/Y')));
        if ($contract->autoValidate) {
            $this->documents->validateInvoice($invoice, $user);
        }

        return $invoice;
    }

    /**
     * Traite tous les contrats échus (nextInvoiceDate ≤ jour) ; rattrape les périodes manquées.
     *
     * @return array{invoices: list<string>, errors: list<string>}
     */
    public function run(User $user, ?Company $company = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $criteria = ['active' => true] + ($company ? ['company' => $company] : []);
        $out = ['invoices' => [], 'errors' => []];
        foreach ($this->em->getRepository(Contract::class)->findBy($criteria) as $contract) {
            $guard = 0;
            while ($contract->nextInvoiceDate <= $today && !$contract->isExpired() && $guard++ < 24) {
                try {
                    $out['invoices'][] = $this->invoiceNow($contract, $user)->number;
                } catch (\Throwable $e) {
                    $out['errors'][] = sprintf('%s : %s', $contract->number, $e->getMessage());
                    break;
                }
            }
        }

        return $out;
    }
}
