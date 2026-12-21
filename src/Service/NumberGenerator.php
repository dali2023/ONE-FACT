<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use App\Entity\Company;
use App\Entity\NumberSequence;
use Doctrine\ORM\EntityManagerInterface;

class NumberGenerator
{
    private const PREFIXES = [
        'quote' => 'DEV',
        'order' => 'CMD',
        'delivery' => 'BL',
        'invoice' => 'FAC',
        'credit_note' => 'AV',
        'purchase_order' => 'BCF',
        'receipt' => 'BR',
        'payment' => 'REC',
        'transfer' => 'TRF',
        'stock_transfer' => 'TRT',
        'inventory' => 'INV',
        'return_note' => 'RET',
        'purchase_request' => 'DA',
        'supplier_invoice' => 'FF',
        'proforma' => 'PRO',
        'contract' => 'CTR',
        'shipment' => 'EXP',
        'thirdparty' => 'TRS',
        'customer' => 'CL',
        'prospect' => 'PR',
        'supplier' => 'FR',
        'opportunity' => 'OPP',
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function generate(Company $company, string $type, ?\DateTimeImmutable $date = null): string
    {
        $prefix = self::PREFIXES[$type] ?? (CommercialDocument::TYPE_PREFIXES[$type] ?? strtoupper(substr($type, 0, 4)));
        $year = (int) ($date ?? new \DateTimeImmutable())->format('Y');

        $seq = $this->em->getRepository(NumberSequence::class)->findOneBy([
            'company' => $company,
            'docType' => $type,
            'year' => $year,
        ]);
        if (!$seq) {
            $seq = new NumberSequence();
            $seq->company = $company;
            $seq->docType = $type;
            $seq->year = $year;
            $seq->lastNumber = 0;
            $this->em->persist($seq);
        }
        $seq->lastNumber++;
        $this->em->flush();

        return sprintf('%s-%d-%04d', $prefix, $year, $seq->lastNumber);
    }
}
