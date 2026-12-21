<?php

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Garde-fous : le noyau démarre, le schéma est complet et les pages publiques répondent. */
class SmokeTest extends WebTestCase
{
    public function testLoginPageIsReachable(): void
    {
        self::ensureKernelShutdown();
        /** @var KernelBrowser $client */
        $client = static::createClient();
        $client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
    }

    public function testProtectedPageRedirectsAnonymousToLogin(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/produits');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', $client->getResponse()->headers->get('Location'));
    }

    public function testEveryEntityHasATable(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $tool = new \Doctrine\ORM\Tools\SchemaTool($em);
        $tool->dropSchema($em->getMetadataFactory()->getAllMetadata());
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
        $tables = array_map(static fn ($t) => trim($t, '`"'), $em->getConnection()->createSchemaManager()->listTableNames());
        foreach ($em->getMetadataFactory()->getAllMetadata() as $meta) {
            $this->assertContains(trim($meta->getTableName(), '`"'), $tables, $meta->getName());
        }
    }
}
