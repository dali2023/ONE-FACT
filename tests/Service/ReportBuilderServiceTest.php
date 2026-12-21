<?php

namespace App\Tests\Service;

use App\Entity\CommercialDocument;
use App\Entity\CompanyMembership;
use App\Entity\User;
use App\Service\ReportBuilderService;
use App\Service\SpreadsheetReader;
use App\Service\XlsxWriter;
use App\Tests\DatabaseTestCase;

class ReportBuilderServiceTest extends DatabaseTestCase
{
    private function userWithRole(\App\Entity\Company $c, string $role, string $email): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = $role;
        $u->password = 'x';
        $u->company = $c;
        $this->em->persist($u);
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = $role;
        $this->em->persist($m);

        return $u;
    }

    private function invoice(\App\Entity\Company $c, string $number, string $date, string $total, $customer, ?User $owner = null): void
    {
        $d = new CommercialDocument();
        $d->company = $c;
        $d->type = 'invoice';
        $d->number = $number;
        $d->status = 'validated';
        $d->thirdParty = $customer;
        $d->owner = $owner;
        $d->issueDate = new \DateTimeImmutable($date);
        $d->total = $total;
        $d->subtotal = $total;
        $this->em->persist($d);
    }

    private function svc(): ReportBuilderService
    {
        return static::getContainer()->get(ReportBuilderService::class);
    }

    public function testFilterGroupAndSort(): void
    {
        $c = $this->company();
        $admin = $this->userWithRole($c, 'admin', 'a@t.io');
        $c1 = $this->customer($c, 'C1');
        $c2 = $this->customer($c, 'C2');
        $this->invoice($c, 'F1', '2026-01-10', '100.00', $c1);
        $this->invoice($c, 'F2', '2026-02-10', '300.00', $c1);
        $this->invoice($c, 'F3', '2026-02-11', '50.00', $c2);
        $this->em->flush();

        $r = $this->svc()->run([
            'dataset' => 'documents', 'columns' => ['thirdParty', 'total'], 'groupBy' => 'thirdParty',
            'filters' => [['field' => 'date', 'op' => 'gte', 'value' => '01/02/2026'], ['field' => 'total', 'op' => 'gt', 'value' => '10']],
            'sortBy' => 'total', 'sortDir' => 'desc',
        ], $c, $admin);

        $this->assertTrue($r['grouped']);
        $this->assertSame(['Client C1', 'Client C2'], array_column($r['rows'], 'thirdParty'));
        $this->assertSame([1, 1], array_column($r['rows'], '_count'));
        $this->assertSame(350.0, $r['totals']['total']);
    }

    public function testContainsFilterAndUnknownFieldsAreIgnored(): void
    {
        $c = $this->company();
        $admin = $this->userWithRole($c, 'admin', 'a@t.io');
        $this->product($c, 'AAA-1');
        $this->product($c, 'BBB-2');
        $this->em->flush();

        $r = $this->svc()->run(['dataset' => 'products', 'columns' => ['sku', 'inexistant'], 'filters' => [['field' => 'sku', 'op' => 'contains', 'value' => 'bbb'], ['field' => 'zzz', 'op' => 'eq', 'value' => '1']]], $c, $admin);

        $this->assertSame(1, $r['count']);
        $this->assertSame('BBB-2', $r['rows'][0]['sku']);
        $this->assertCount(1, $r['headers']);
    }

    public function testCommercialOnlySeesOwnDocuments(): void
    {
        $c = $this->company();
        $com = $this->userWithRole($c, 'commercial', 'c@t.io');
        $other = $this->userWithRole($c, 'commercial', 'o@t.io');
        $t = $this->customer($c);
        $this->invoice($c, 'MINE', '2026-01-01', '10.00', $t, $com);
        $this->invoice($c, 'THEIRS', '2026-01-01', '20.00', $t, $other);
        $this->em->flush();

        $r = $this->svc()->run(['dataset' => 'documents', 'columns' => ['number']], $c, $com);

        $this->assertSame(['MINE'], array_column($r['rows'], 'number'));
    }

    public function testDatasetPermissionIsEnforced(): void
    {
        $c = $this->company();
        $com = $this->userWithRole($c, 'commercial', 'c@t.io');
        $this->em->flush();
        $perm = static::getContainer()->get(\App\Service\PermissionService::class);
        if ($perm->can($com, 'stock.view')) {
            $this->markTestSkipped('Le rôle commercial a accès au stock dans cette configuration.');
        }

        $this->expectException(\DomainException::class);
        $this->svc()->run(['dataset' => 'stock'], $c, $com);
    }

    public function testXlsxRoundTripWithProjectReader(): void
    {
        $bin = (new XlsxWriter())->build('Test', ['Nom', 'Montant'], [['Café & thé <x>', 12.5], ['Autre', 3]], ['text', 'money'], ['Total', 15.5]);
        $path = tempnam(sys_get_temp_dir(), 't').'.xlsx';
        file_put_contents($path, $bin);
        $read = (new SpreadsheetReader())->read($path, 'xlsx');
        @unlink($path);

        $this->assertSame(['Nom', 'Montant'], $read['headers']);
        $this->assertSame('Café & thé <x>', $read['rows'][0][0]);
        $this->assertSame('15.5', $read['rows'][2][1]);
    }
}
