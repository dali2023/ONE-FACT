<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Condition de règlement à échéances multiples : acompte + solde, 3 × 30/60/90 jours, fin de mois…
 * Chaque échéance = % du total TTC, délai en jours, option « fin de mois » (+ jours de grâce après).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_payment_term_code', columns: ['company_id', 'code'])]
class PaymentTerm
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Company $company = null;

    #[ORM\Column(length: 30)]
    public string $code = '';

    #[ORM\Column(length: 120)]
    public string $name = '';

    /** @var list<array{percent: float, days: int, endOfMonth: bool, label: string}> */
    #[ORM\Column(type: Types::JSON)]
    public array $installments = [];

    /** Escompte pour paiement anticipé : % du total TTC si réglé dans les N jours suivant la date de facture. */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, options: ['default' => '0.00'])]
    public string $earlyDiscountPercent = '0.00';

    #[ORM\Column(options: ['default' => 0])]
    public int $earlyDiscountDays = 0;

    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    public function getSummary(): string
    {
        $discount = (float) $this->earlyDiscountPercent > 0 ? sprintf(' · escompte %s %% sous %d j', rtrim(rtrim(number_format((float) $this->earlyDiscountPercent, 2, ',', ''), '0'), ','), $this->earlyDiscountDays) : '';

        return $discount === '' ? $this->summaryInstallments() : $this->summaryInstallments().$discount;
    }

    private function summaryInstallments(): string
    {
        return implode(' + ', array_map(
            fn (array $i) => rtrim(rtrim(number_format((float) $i['percent'], 2, ',', ''), '0'), ',').' % à '.(int) $i['days'].' j'.(!empty($i['endOfMonth']) ? ' fin de mois' : ''),
            $this->installments,
        ));
    }

    /** Calcule le plan d'échéances d'un montant total à partir d'une date d'émission. @return list<array{date: \DateTimeImmutable, amount: float, percent: float, label: string}> */
    public function schedule(float $total, \DateTimeImmutable $issue, int $decimals = 2): array
    {
        $rows = [];
        $allocated = 0.0;
        $n = count($this->installments);
        foreach ($this->installments as $idx => $i) {
            $date = $issue->modify('+'.(int) $i['days'].' days');
            if (!empty($i['endOfMonth'])) {
                $date = $date->modify('last day of this month');
            }
            // Le dernier terme absorbe l'arrondi pour que la somme égale exactement le total.
            $amount = $idx === $n - 1 ? round($total - $allocated, $decimals) : round($total * (float) $i['percent'] / 100, $decimals);
            $allocated += $amount;
            $rows[] = ['date' => $date, 'amount' => $amount, 'percent' => (float) $i['percent'], 'label' => (string) ($i['label'] ?? '')];
        }

        return $rows;
    }
}
