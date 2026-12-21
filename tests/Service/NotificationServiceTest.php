<?php

namespace App\Tests\Service;

use App\Entity\CompanyMembership;
use App\Entity\Notification;
use App\Entity\User;
use App\Service\NotificationService;
use App\Tests\DatabaseTestCase;

class NotificationServiceTest extends DatabaseTestCase
{
    private function user(\App\Entity\Company $c, string $email, bool $active = true): User
    {
        $u = new User();
        $u->email = $email;
        $u->name = ucfirst(strtok($email, '@'));
        $u->password = 'x';
        $u->company = $c;
        $u->active = $active;
        $this->em->persist($u);

        return $u;
    }

    private function svc(): NotificationService
    {
        return static::getContainer()->get(NotificationService::class);
    }

    public function testDedupeKeyNotifiesOnlyOncePerRecipient(): void
    {
        $c = $this->company();
        $u = $this->user($c, 'a@test.io');
        $this->em->flush();

        $first = $this->svc()->notify($c, $u, 'alert', 'Facture échue', null, '/x', 'danger', 'overdue:1');
        $second = $this->svc()->notify($c, $u, 'alert', 'Facture échue', null, '/x', 'danger', 'overdue:1');
        $other = $this->svc()->notify($c, $u, 'alert', 'Autre facture', null, '/y', 'danger', 'overdue:2');

        $this->assertSame([1, 0, 1], [$first, $second, $other]);
        $this->assertSame(2, $this->svc()->unreadCount($u));
    }

    public function testInactiveUsersAndOwnActionsAreSkippedButMessagesAreDelivered(): void
    {
        $c = $this->company();
        $a = $this->user($c, 'a@test.io');
        $off = $this->user($c, 'off@test.io', false);
        $this->em->flush();

        $this->assertSame(0, $this->svc()->notify($c, [$a, $off], 'info', 'Fait', null, null, 'info', null, $a));
        $this->assertSame(1, $this->svc()->notify($c, [$a, $off], 'message', 'Note perso', 'x', null, 'info', null, $a));
        $this->assertSame(0, $this->svc()->unreadCount($off));
    }

    public function testMarkReadAndMarkAllRead(): void
    {
        $c = $this->company();
        $u = $this->user($c, 'a@test.io');
        $this->em->flush();
        foreach (['n1', 'n2', 'n3'] as $k) {
            $this->svc()->notify($c, $u, 'info', $k, null, null, 'info', $k);
        }
        $n = $this->em->getRepository(Notification::class)->findOneBy(['title' => 'n1']);
        $this->svc()->markRead($n);
        $this->assertSame(2, $this->svc()->unreadCount($u));

        $this->assertSame(2, $this->svc()->markAllRead($u));
        $this->assertSame(0, $this->svc()->unreadCount($u));
    }

    public function testUsersWithRolesUsesActiveMemberships(): void
    {
        $c = $this->company();
        $dir = $this->user($c, 'dir@test.io');
        $com = $this->user($c, 'com@test.io');
        foreach ([[$dir, 'direction'], [$com, 'commercial']] as [$u, $role]) {
            $m = new CompanyMembership();
            $m->user = $u;
            $m->company = $c;
            $m->role = $role;
            $this->em->persist($m);
        }
        $this->em->flush();

        $found = $this->svc()->usersWithRoles($c, ['admin', 'direction']);

        $this->assertSame(['dir@test.io'], array_map(static fn (User $u) => $u->email, $found));
    }

    public function testScanIsIdempotentAndFlagsLowStock(): void
    {
        $c = $this->company();
        $u = $this->user($c, 'stock@test.io');
        $m = new CompanyMembership();
        $m->user = $u;
        $m->company = $c;
        $m->role = 'stock';
        $this->em->persist($m);
        $p = $this->product($c);
        $p->minStock = '5.000';
        $this->em->flush();

        $this->assertSame(1, $this->svc()->scan($c));
        $this->assertSame(0, $this->svc()->scan($c));
    }
}
