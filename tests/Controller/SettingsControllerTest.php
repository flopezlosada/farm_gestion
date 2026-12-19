<?php

namespace App\Tests\Controller;

use App\Entity\CronRun;
use App\Entity\Setting;
use App\Service\AppSettings;
use App\Service\SettingsTopic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Pantalla de configuración (/gestion/settings): render, guardado de
 * toggles y aplicación de defaults cuando no hay override.
 */
class SettingsControllerTest extends AbstractAuthenticatedTest
{
    /**
     * Limpia los overrides persistidos para no contaminar otros tests: sin
     * filas en `setting`, todo vuelve a los defaults del catálogo.
     */
    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ($em->getRepository(Setting::class)->findAll() as $setting) {
            $em->remove($setting);
        }
        // El registro de ejecuciones también: los tests de la pantalla siembran
        // filas a mano y las ejecuciones manuales dejan la suya.
        foreach ($em->getRepository(CronRun::class)->findAll() as $run) {
            $em->remove($run);
        }
        $em->flush();

        parent::tearDown();
    }

    /**
     * La pantalla renderiza con todos los ajustes del catálogo.
     */
    public function testIndexRendersAllCatalogSettings(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        foreach (array_merge(array_keys(AppSettings::BOOLEANS), array_keys(AppSettings::INTEGERS)) as $name) {
            $this->assertCount(
                1,
                $crawler->filter(sprintf('input[name="settings[%s]"]', $name)),
                sprintf('Falta el ajuste "%s" en la pantalla.', $name)
            );
        }
        // Los de texto del form general: tres van dentro de su tarea, y si uno
        // dejara de pintarse quedaría inaccesible sin que nada avisara.
        foreach (AppSettings::STRINGS as $name => $definition) {
            if ($definition['general'] ?? false) {
                $this->assertCount(
                    1,
                    $crawler->filter(sprintf('input[name="settings[%1$s]"], textarea[name="settings[%1$s]"]', $name)),
                    sprintf('Falta el ajuste de texto "%s" en la pantalla.', $name)
                );
            }
        }
        // La hora se edita con dos campos (hora : minutos), uno por parte.
        foreach (array_keys(AppSettings::TIMES) as $name) {
            $this->assertCount(1, $crawler->filter(sprintf('input[name="settings[%s][h]"]', $name)));
            $this->assertCount(1, $crawler->filter(sprintf('input[name="settings[%s][m]"]', $name)));
        }
    }

    /**
     * «Antelación» y «Hora» del cierre son una sola decisión: salen en UNA fila,
     * con sus dos campos, y la hora no vuelve a salir como fila propia.
     */
    public function testElCierreDelPlazoSaleEnUnaSolaFilaConSusDosCampos(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $row = $crawler->filter('[data-cfg-item]')->reduce(
            static fn (Crawler $item): bool => $item->filter('input[name="settings[delivery.deadline_days_before]"]')->count() === 1,
        );
        $this->assertCount(1, $row);
        $this->assertCount(1, $row->filter('input[name="settings[delivery.deadline_time][h]"]'));
        $this->assertCount(1, $row->filter('input[name="settings[delivery.deadline_time][m]"]'));
        $this->assertCount(1, $row->filter('[data-cfg-example="deadline"]'), 'El ejemplo se recalcula con los dos valores.');
        $this->assertStringContainsString('Cierre del plazo de cambios', $row->text());
    }

    /**
     * Cada ajuste numérico trae sus botones −/+ accesibles por teclado.
     */
    public function testLosAjustesNumericosLlevanBotonesMasYMenos(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertCount(2 * count(AppSettings::INTEGERS), $crawler->filter('button[data-cfg-step]'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $crawler->filter('[data-delivery-day]')->attr('data-delivery-day'));
    }

    /**
     * La pantalla se ordena por tema: el módulo, sus ajustes y sus tareas van
     * en la misma tarjeta, y el interruptor de email de una tarea va DENTRO
     * del bloque de esa tarea, no suelto en otra sección.
     */
    public function testIndexGroupsSettingsByTopicWithEmailInsideItsTask(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        $topic = $crawler->filter('section#voluntariado');
        $this->assertCount(1, $topic, 'Falta la tarjeta del tema Voluntariado.');
        $this->assertCount(1, $topic->filter(sprintf('input[name="settings[%s]"]', AppSettings::FEATURE_VOLUNTEERING)));

        $task = $this->taskBlock($crawler, AppSettings::CRON_VOLUNTEER_CALLS);
        $this->assertCount(1, $task->filter(sprintf('input[name="settings[%s]"]', AppSettings::EMAIL_VOLUNTEERING)));
        $this->assertCount(1, $task->filter(sprintf('input[name="settings[%s]"]', AppSettings::VOLUNTEERING_ESCALATION_HOURS)));

        // Cada tema tiene su enlace en el menú lateral, enlazado a su ancla.
        $this->assertCount(1, $crawler->filter('.csa-sidebar a[href="/gestion/settings/#reparto"]'));
    }

    /**
     * Una tarea que falló pide atención: el aviso de cabecera enlaza a su tema
     * y, dentro, la tarea lleva fondo propio. El detalle va plegado como el
     * de las demás: con 20 tareas a la vez, abrirlas todas hacía la pantalla
     * inmanejable.
     */
    public function testFailedTaskIsFlaggedInHeaderMenuAndOpenDetail(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->clearRuns();
        $this->seedRun(AppSettings::CRON_GENERATE_WEEKLY_DELIVERY, CronRun::STATUS_FAILED, '-1 hour');

        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('.cfg-health a[href="#reparto"]'), 'El aviso de cabecera enlaza al tema de la tarea.');
        // La tarea se señala en su sitio, con fondo propio.
        $block = $this->taskBlock($crawler, AppSettings::CRON_GENERATE_WEEKLY_DELIVERY);
        $this->assertStringContainsString('is-attention', (string) $block->attr('class'));
        $this->assertCount(0, $block->filter('details[open]'), 'El detalle va plegado de salida.');
        $this->assertContains('Falló', $this->taskBadges($crawler, AppSettings::CRON_GENERATE_WEEKLY_DELIVERY));
    }

    /**
     * La ayuda no enseña el nombre del comando: es un dato de programador.
     */
    public function testHelpHidesCommandNames(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $text = implode("\n", $crawler->filter('.cfg-topic')->each(static fn (Crawler $topic): string => $topic->text()));
        $this->assertStringNotContainsString('(app:', $text);
    }

    /**
     * Guardar con un toggle marcado lo persiste; al recargar, la pantalla lo
     * muestra encendido y AppSettings lo lee como true.
     */
    public function testSavePersistsToggles(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $form = $crawler->selectButton('Guardar configuración')->form();
        $form[sprintf('settings[%s]', AppSettings::SELF_REGISTRATION)]->tick();
        // Su default es true, así que viene marcado del HTML; lo desmarcamos
        // para comprobar que, ausente del POST, el controller lo apaga.
        $form[sprintf('settings[%s]', AppSettings::EMAIL_ADMIN_DELIVERY_SUMMARY)]->untick();
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/settings/');

        $settings = static::getContainer()->get(AppSettings::class);
        $this->assertTrue($settings->getBool(AppSettings::SELF_REGISTRATION));
        // Desmarcado en el form ⇒ se guarda apagado, aunque su default sea true.
        $this->assertFalse($settings->getBool(AppSettings::EMAIL_ADMIN_DELIVERY_SUMMARY));
    }

    /**
     * Sin override persistido mandan los defaults del catálogo: alta cerrada,
     * recordatorio apagado, resumen a admin encendido.
     */
    public function testDefaultsApplyWithoutOverrides(): void
    {
        $settings = static::getContainer()->get(AppSettings::class);

        $this->assertFalse($settings->getBool(AppSettings::SELF_REGISTRATION));
        $this->assertFalse($settings->getBool(AppSettings::EMAIL_PICKUP_REMINDER));
        $this->assertTrue($settings->getBool(AppSettings::EMAIL_ADMIN_DELIVERY_SUMMARY));
    }

    /**
     * Los enteros y la hora sin override devuelven el default del catálogo.
     */
    public function testNumericAndTimeDefaultsApplyWithoutOverrides(): void
    {
        $settings = static::getContainer()->get(AppSettings::class);

        $this->assertSame(2, $settings->getInt(AppSettings::PICKUP_REMINDER_DAYS_BEFORE));
        $this->assertSame(1, $settings->getInt(AppSettings::DEADLINE_DAYS_BEFORE));
        $this->assertSame('23:59', $settings->getTime(AppSettings::DEADLINE_TIME));
    }

    /**
     * Guardar un entero lo persiste, y un valor fuera de rango se recorta al
     * máximo del catálogo (la antelación de cierre va de 0 a 7 días).
     */
    public function testSavePersistsAndClampsIntegers(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $form = $crawler->selectButton('Guardar configuración')->form();
        $form[sprintf('settings[%s]', AppSettings::PICKUP_REMINDER_DAYS_BEFORE)]->setValue('3');
        $form[sprintf('settings[%s]', AppSettings::DEADLINE_DAYS_BEFORE)]->setValue('99'); // fuera de rango
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/settings/');

        $settings = static::getContainer()->get(AppSettings::class);
        $this->assertSame(3, $settings->getInt(AppSettings::PICKUP_REMINDER_DAYS_BEFORE));
        $this->assertSame(7, $settings->getInt(AppSettings::DEADLINE_DAYS_BEFORE), 'La antelación se recorta al máximo (7).');
    }

    /**
     * setTime persiste el "HH:MM"; un valor con formato inválido cae al
     * default (23:59), nunca queda una hora corrupta en BBDD.
     */
    public function testSetTimePersistsAndFallsBackOnInvalid(): void
    {
        $settings = static::getContainer()->get(AppSettings::class);

        $settings->setTime(AppSettings::DEADLINE_TIME, '20:00');
        $this->assertSame('20:00', $settings->getTime(AppSettings::DEADLINE_TIME));

        $settings->setTime(AppSettings::DEADLINE_TIME, '99:99'); // inválido
        $this->assertSame('23:59', $settings->getTime(AppSettings::DEADLINE_TIME), 'Una hora inválida cae al default.');
    }

    /**
     * Los dos campos de hora (hora : minutos) se combinan y normalizan a
     * "HH:MM" con dos dígitos al guardar el formulario, aunque lleguen sin el
     * cero de relleno.
     */
    public function testSaveCombinesTimeFieldsIntoValue(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $form = $crawler->selectButton('Guardar configuración')->form();
        $form[sprintf('settings[%s][h]', AppSettings::DEADLINE_TIME)]->setValue('9');
        $form[sprintf('settings[%s][m]', AppSettings::DEADLINE_TIME)]->setValue('5');
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/settings/');

        $settings = static::getContainer()->get(AppSettings::class);
        $this->assertSame('09:05', $settings->getTime(AppSettings::DEADLINE_TIME));
    }

    /**
     * El destinatario del resumen a administración (STRING marcado 'general') se pinta en el
     * form general y se guarda, admitiendo varias direcciones separadas por comas. Así se
     * configura el email del digest sin tocar el cron de cdmon.
     */
    public function testSavePersistsAdminSummaryRecipient(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $field = sprintf('settings[%s]', AppSettings::EMAIL_ADMIN_DELIVERY_SUMMARY_TO);
        $this->assertCount(1, $crawler->filter(sprintf('input[name="%s"]', $field)), 'Falta el campo del destinatario del resumen en el form general.');

        $form = $crawler->selectButton('Guardar configuración')->form();
        $form[$field]->setValue('csa@csavegadejarama.org, otra@csavegadejarama.org');
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/settings/');

        $settings = static::getContainer()->get(AppSettings::class);
        $this->assertSame(
            'csa@csavegadejarama.org, otra@csavegadejarama.org',
            $settings->getString(AppSettings::EMAIL_ADMIN_DELIVERY_SUMMARY_TO),
        );
    }

    /**
     * Cada tarea automática expone su formulario de
     * ejecución manual (y el de previsualización en los que la ofrecen).
     */
    public function testCronSectionExposesRunForms(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        // Cada cron tiene su form de ejecución real.
        $this->assertCount(1, $crawler->filter('#cronrun-cron_generate_weekly_delivery'));
        $this->assertCount(1, $crawler->filter('#cronrun-cron_purge_usage_hits'));
        // Los de email ofrecen además previsualización (dry-run).
        $this->assertCount(1, $crawler->filter('#crondry-cron_pickup_reminder'));
        $this->assertCount(1, $crawler->filter('#crondry-cron_admin_delivery_summary'));
        // Los de mantenimiento NO ofrecen previsualización.
        $this->assertCount(0, $crawler->filter('#crondry-cron_purge_usage_hits'));
    }

    /**
     * Lanzar a mano un cron de mantenimiento (la purga, idempotente y sin
     * email) lo ejecuta en proceso, redirige y muestra la salida del comando.
     */
    public function testManualCronRunExecutesAndShowsOutput(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        // El form lleva su token CSRF y los campos ocultos (cron + mode=run).
        $form = $crawler->filter('#cronrun-cron_purge_usage_hits')->form();
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/settings/');
        $crawler = $client->followRedirect();
        $this->assertStringContainsString('Resultado:', $crawler->text());
    }

    /**
     * EL CRITERIO DE ACEPTACIÓN del paso 1: entrando en la pantalla se ve de un
     * vistazo qué hizo cada tarea la última vez. Tres resultados que antes eran
     * indistinguibles —todos salían en verde y callados, y eso es lo que dejó
     * pasar dos semanas de cron caído— tienen que leerse distintos: hizo su
     * trabajo, corrió y no había nada que hacer, y corrió pero no pudo entregar.
     */
    public function testLaPantallaDistingueTrabajoHechoDeNadaQueHacerYDeNoEntregar(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->seedRun(AppSettings::CRON_GENERATE_WEEKLY_DELIVERY, CronRun::STATUS_DONE, '-2 hours', CronRun::TRIGGER_MANUAL);
        $this->seedRun(AppSettings::CRON_ADMIN_DELIVERY_SUMMARY, CronRun::STATUS_NOTHING_TO_DO, '-3 hours');
        $this->seedRun(AppSettings::CRON_PURGE_USAGE_HITS, CronRun::STATUS_DISABLED, '-4 hours');

        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        $text = $crawler->text();
        $this->assertStringContainsString('Hizo su trabajo', $text, 'El resultado de la última ejecución sale en el panel de la tarea.');
        $this->assertStringContainsString('no había nada que hacer', $text, 'Corrió y no había nada que hacer: es sano, y distinto de estar apagada.');
        $this->assertContains('Al día', $this->taskBadges($crawler, AppSettings::CRON_GENERATE_WEEKLY_DELIVERY));
        $this->assertStringContainsString('a mano', $text, 'Una ejecución manual no debe hacerse pasar por el reloj.');
        $this->assertStringContainsString('los lunes a las 06:00', $text, 'La cadencia declarada se pinta junto a la tarea.');

        // Esta tarea tiene su interruptor ENCENDIDO y corrió: lo que la frenó fue
        // un ajuste de aguas abajo. Decir "Apagada" aquí contradecía al
        // interruptor en verde de la misma fila.
        //
        // Se miran las INSIGNIAS de su bloque, no el texto: en la página hay
        // otras tareas realmente apagadas, y además el texto de ayuda de esta
        // misma empieza por "Apagada, el rastro se acumula sin límite".
        $badges = $this->taskBadges($crawler, AppSettings::CRON_PURGE_USAGE_HITS);
        $this->assertContains('No entrega', $badges);
        $this->assertNotContains('Apagada', $badges);
    }

    /**
     * Una tarea sin ninguna ejecución registrada se muestra como tal, no como
     * caída: no hay referencia desde la que medir un retraso, y una alarma el
     * primer día tras el despliegue enseña a ignorar la pantalla.
     */
    public function testLaPantallaMarcaLasTareasSinRegistroComoTales(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->clearRuns();
        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Sin registro todavía', $crawler->text());
    }

    /**
     * …pero una tarea con su PROPIO interruptor apagado no corre nunca, así que
     * en ella "sin registro" no es una anomalía: es lo esperado. Marcarla en
     * ámbar la deja pidiendo atención para siempre, y una pantalla con alarmas
     * perpetuas se deja de mirar — el mismo mecanismo por el que pasaron dos
     * semanas de cron caído sin que nadie se enterara.
     */
    public function testUnaTareaApagadaNoSeMarcaComoSinRegistroSinoComoApagada(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->clearRuns();
        // Se apaga a mano una que viene encendida por defecto: así se comprueba
        // que el estado sale del interruptor y no del default del catálogo.
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::CRON_PURGE_USAGE_HITS, false);

        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertResponseIsSuccessful();
        // Acotado a las insignias de ESA tarea: en la misma pantalla hay otras
        // encendidas y sin registro, y ésas sí deben decir "sin registro". Y por
        // el texto no vale, que su propia ayuda ya contiene la palabra "Apagada".
        $badges = $this->taskBadges($crawler, AppSettings::CRON_PURGE_USAGE_HITS);

        $this->assertContains('Apagada', $badges);
        $this->assertNotContains('Sin registro todavía', $badges);
    }

    /**
     * Una tarea HABILITADA que se pasa de su plazo máximo de retraso se marca
     * fuera de plazo. El recordatorio es diario con 36 horas de margen, así que
     * una última ejecución de hace cinco días es una caída.
     */
    public function testLaPantallaMarcaFueraDePlazoLaTareaHabilitadaQueSePasaDelPlazo(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->seedRun(AppSettings::CRON_PICKUP_REMINDER, CronRun::STATUS_DONE, '-5 days');
        $crawler = $client->request('GET', '/gestion/settings/');

        $badges = $this->taskBadges($crawler, AppSettings::CRON_PICKUP_REMINDER);
        $this->assertContains('Atrasada · 5 días', $badges);
        $this->assertNotContains('Al día', $badges, 'Atrasada y al día a la vez se contradicen.');
    }

    /**
     * Si TODAS las tareas de un tema van atrasadas, el aviso del tema habla del
     * planificador una sola vez; con una sola atrasada no hay aviso de tema.
     */
    public function testElTemaAvisaDelPlanificadorSoloSiTodasSusTareasVanAtrasadas(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->clearRuns();
        $this->seedRun(AppSettings::CRON_PICKUP_REMINDER, CronRun::STATUS_DONE, '-5 days');
        $crawler = $client->request('GET', '/gestion/settings/');
        $this->assertCount(0, $crawler->filter('#reparto .csa-callout--danger'), 'Con una sola tarea atrasada no hay aviso de tema.');

        foreach (array_keys(AppSettings::CRONS) as $task) {
            if (AppSettings::BOOLEANS[$task]['group'] === SettingsTopic::Delivery) {
                static::getContainer()->get(AppSettings::class)->setBool($task, true);
                $this->seedRun($task, CronRun::STATUS_DONE, '-30 days');
            }
        }
        $crawler = $client->request('GET', '/gestion/settings/');
        $this->assertCount(1, $crawler->filter('#reparto .csa-callout--danger'));
        $this->assertStringContainsString('planificador', $crawler->filter('#reparto .csa-callout--danger')->text());
    }

    /**
     * Una tarea apagada a propósito NO se marca fuera de plazo, aunque lleve
     * meses sin correr: si no, la pantalla se llena de falsas alarmas y deja de
     * servir para lo que se hizo.
     */
    public function testUnaTareaApagadaNoSeMarcaFueraDePlazo(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->clearRuns();

        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::CRON_PICKUP_REMINDER, false);
        $this->seedRun(AppSettings::CRON_PICKUP_REMINDER, CronRun::STATUS_DISABLED, '-90 days');

        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertStringNotContainsString('Atrasada', $crawler->text());
    }

    /**
     * La incoherencia que de otro modo es invisible: el recordatorio depende del
     * congelado semanal (sólo lee cestas ya congeladas), así que con el congelado
     * apagado corre en verde sin avisar a nadie. La pantalla lo dice.
     */
    public function testLaPantallaAvisaDeUnaDependenciaApagada(): void
    {
        $client = $this->createAuthenticatedClient();
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::CRON_GENERATE_WEEKLY_DELIVERY, false);

        $crawler = $client->request('GET', '/gestion/settings/');

        $this->assertStringContainsString('Depende de', $crawler->text());
        $this->assertStringContainsString('Congelar el listado semanal', $crawler->text());
    }

    /**
     * El bloque de UNA tarea concreta dentro de la pantalla.
     *
     * Hace falta porque las aserciones sobre el texto de la página entera pasan
     * por casualidad: siete tareas comparten vocabulario, así que buscar
     * "Apagada" en todo el HTML no dice nada de la tarea que se está probando.
     * La etiqueta se lee del catálogo y no se copia, para que renombrarla no
     * rompa el test.
     *
     * @param Crawler $crawler Página ya cargada.
     * @param string  $taskKey Clave de la tarea en el manifiesto.
     */
    private function taskBlock(Crawler $crawler, string $taskKey): Crawler
    {
        $label = AppSettings::BOOLEANS[$taskKey]['label'];
        $block = $crawler->filter('.csa-cron')->reduce(
            static fn (Crawler $node): bool => str_contains($node->text(), $label)
        );

        $this->assertCount(1, $block, sprintf('No se encontró el bloque de la tarea «%s».', $label));

        return $block;
    }

    /**
     * Las INSIGNIAS de estado de una tarea, ya limpias.
     *
     * Mirar las insignias y no el texto del bloque no es quisquillosería: el
     * texto de ayuda de un ajuste habla de sus propios estados («Apagada, el
     * rastro se acumula sin límite»), así que buscar una palabra en todo el
     * bloque da verde aunque la insignia diga justo lo contrario. Ya me pasó con
     * estos dos tests.
     *
     * @param Crawler $crawler Página ya cargada.
     * @param string  $taskKey Clave de la tarea en el manifiesto.
     * @return list<string> Etiquetas de las insignias de ese bloque.
     */
    private function taskBadges(Crawler $crawler, string $taskKey): array
    {
        return $this->taskBlock($crawler, $taskKey)
            ->filter('.csa-badge')
            ->each(static fn (Crawler $badge): string => trim($badge->text()));
    }

    /**
     * Vacía el registro de ejecuciones. Necesario en los tests que comprueban
     * una AUSENCIA: otras clases de la suite ejecutan tareas y dejan sus filas.
     */
    private function clearRuns(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ($em->getRepository(CronRun::class)->findAll() as $run) {
            $em->remove($run);
        }
        $em->flush();
    }

    /**
     * Siembra una ejecución ya cerrada, para poder comprobar cómo la pinta la
     * pantalla sin tener que ejecutar la tarea de verdad.
     *
     * @param string $taskKey Clave de la tarea en el manifiesto.
     * @param string $status  Uno de los CronRun::STATUS_*.
     * @param string $ago     Desplazamiento relativo, p. ej. '-5 days'.
     * @param string $trigger CronRun::TRIGGER_SCHEDULE o TRIGGER_MANUAL.
     */
    private function seedRun(string $taskKey, string $status, string $ago, string $trigger = CronRun::TRIGGER_SCHEDULE): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $startedAt = (new \DateTimeImmutable())->modify($ago);

        $run = (new CronRun())
            ->setTaskKey($taskKey)
            ->setCommand(AppSettings::CRONS[$taskKey]['command'])
            ->setStatus($status)
            ->setTriggerSource($trigger)
            ->setStartedAt($startedAt)
            ->setFinishedAt($startedAt->modify('+3 seconds'))
            ->setExitCode(0);

        $em->persist($run);
        $em->flush();
    }

    /**
     * Un cron desconocido en el POST se rechaza (lista blanca {@see AppSettings::CRONS})
     * sin ejecutar nada.
     */
    public function testManualCronRunRejectsUnknownTask(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/gestion/settings/');

        // Token válido tomado de un form ya renderizado (misma sesión).
        $token = $crawler->filter('#cronrun-cron_purge_usage_hits input[name="_csrf_token"]')->attr('value');

        $client->request('POST', '/gestion/settings/cron/run', [
            '_csrf_token' => $token,
            'cron' => 'cron.no_existe',
            'mode' => 'run',
        ]);

        $this->assertResponseRedirects('/gestion/settings/');
        $crawler = $client->followRedirect();
        $this->assertStringContainsString('Tarea desconocida', $crawler->text());
    }
}
