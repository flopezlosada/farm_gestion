<?php

namespace App\Tests\Service;

use App\Service\AppSettings;
use App\Service\SettingsTopic;
use PHPUnit\Framework\TestCase;

/**
 * Coherencia del catálogo de ajustes con la pantalla de configuración, que se
 * ordena por tema y pinta cada ajuste con `task` dentro de su tarea.
 */
class SettingsCatalogTest extends TestCase
{
    /**
     * Todas las entradas de los cuatro catálogos, con su clave.
     *
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function catalogEntries(): iterable
    {
        foreach ([AppSettings::BOOLEANS, AppSettings::INTEGERS, AppSettings::TIMES, AppSettings::STRINGS] as $catalog) {
            foreach ($catalog as $name => $definition) {
                yield $name => [$name, $definition];
            }
        }
    }

    /**
     * Cada ajuste declara su tema como {@see SettingsTopic}: una cadena libre
     * mal escrita crearía en silencio una sección nueva con un solo ajuste.
     *
     * @param array<string, mixed> $definition
     *
     * @dataProvider catalogEntries
     */
    public function testEveryEntryBelongsToATopic(string $name, array $definition): void
    {
        $this->assertInstanceOf(SettingsTopic::class, $definition['group'], sprintf('«%s» no tiene un tema válido.', $name));
    }

    /**
     * Un ajuste con `task` se pinta dentro de esa tarea: la tarea tiene que
     * existir y estar en el MISMO tema. Si no, el ajuste desaparecería de la
     * pantalla (su tarea no sale en ningún sitio) o saldría bajo un tema que
     * su propio catálogo contradice.
     *
     * @param array<string, mixed> $definition
     *
     * @dataProvider catalogEntries
     */
    public function testAttachedSettingPointsToATaskOfItsOwnTopic(string $name, array $definition): void
    {
        $task = $definition['task'] ?? null;
        if ($task === null) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertArrayHasKey($task, AppSettings::CRONS, sprintf('«%s» apunta a «%s», que no es una tarea.', $name, $task));
        $this->assertNotSame($name, $task, 'Una tarea no puede ir dentro de sí misma.');
        $this->assertSame(
            AppSettings::BOOLEANS[$task]['group'],
            $definition['group'],
            sprintf('«%s» va dentro de «%s», pero declara otro tema.', $name, $task),
        );
    }

    /**
     * Cada tema tiene etiqueta y descripción, y su valor sirve de ancla en la
     * URL: sólo minúsculas, cifras y guiones.
     */
    public function testTopicsHaveLabelDescriptionAndUrlSafeSlug(): void
    {
        foreach (SettingsTopic::cases() as $topic) {
            $this->assertNotSame('', $topic->label());
            $this->assertNotSame('', $topic->description());
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $topic->value);
        }
    }

    /**
     * Un ajuste `merged_into` se pinta dentro de otro: el destino tiene que
     * ser un ajuste numérico del MISMO tema. Si no, el campo desaparecería de
     * la pantalla o saldría bajo un ajuste que no es el suyo.
     *
     * @param array<string, mixed> $definition
     *
     * @dataProvider catalogEntries
     */
    public function testMergedSettingPointsToAnIntegerOfItsOwnTopic(string $name, array $definition): void
    {
        $target = $definition['merged_into'] ?? null;
        if ($target === null) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertArrayHasKey($target, AppSettings::INTEGERS, sprintf('«%s» se junta con «%s», que no es un ajuste numérico.', $name, $target));
        $this->assertSame(AppSettings::INTEGERS[$target]['group'], $definition['group']);
    }

    /**
     * El ejemplo de un ajuste lo calcula el JavaScript de la pantalla, que sólo
     * conoce unas clases de ejemplo: una desconocida rompería el script entero.
     *
     * @param array<string, mixed> $definition
     *
     * @dataProvider catalogEntries
     */
    public function testExampleIsOneTheScreenKnows(string $name, array $definition): void
    {
        $example = $definition['example'] ?? null;
        if ($example === null) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertContains($example, ['days_before', 'deadline'], sprintf('«%s» pide un ejemplo que la pantalla no sabe calcular.', $name));
    }
}
