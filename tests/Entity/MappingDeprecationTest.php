<?php

namespace App\Tests\Entity;

use App\Entity\DailyClick;
use App\Entity\Link;
use App\Entity\Member;
use Doctrine\Deprecations\Deprecation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le mapping ne doit déclencher aucune dépréciation de Doctrine : en production, elles sont écrites au journal à chaque démarrage.
 * Les métadonnées sont lues ici sans passer par le cache, et les dépréciations de Doctrine sont rendues visibles (elles ne le sont que
 * si on les active, comme le fait le mode debug).
 */
class MappingDeprecationTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function entities(): iterable
    {
        yield 'DailyClick' => [DailyClick::class];
        yield 'Link' => [Link::class];
        yield 'Member' => [Member::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('entities')]
    public function testTheMappingTriggersNoDeprecation(string $class): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $messages = [];
        Deprecation::enableWithTriggerError();
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $metadata = new ClassMetadata($class, $entityManager->getConfiguration()->getNamingStrategy(), $entityManager->getConfiguration()->getTypedFieldMapper());
            $metadata->wakeupReflection(new RuntimeReflectionService());
            $entityManager->getConfiguration()->getMetadataDriverImpl()?->loadMetadataForClass($class, $metadata);
        } finally {
            restore_error_handler();
            Deprecation::disable();
        }

        $this->assertSame([], $messages);
    }
}
