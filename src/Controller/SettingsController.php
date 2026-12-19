<?php

namespace App\Controller;

use App\Entity\CronRun;
use App\Entity\User;
use App\Repository\CronRunRepository;
use App\Service\AppSettings;
use App\Service\SettingsTopic;
use App\Service\Cron\CronRunMode;
use App\Service\Cron\CronRunner;
use App\Service\Cron\CronTaskRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Pantalla de configuración de la app: los toggles declarados en
 * {@see AppSettings::BOOLEANS}, agrupados. Sólo administración.
 *
 * Las tareas programadas se pintan además con su última ejecución y su estado,
 * porque hasta agosto de 2026 esta pantalla mostraba interruptores pero no si
 * las tareas corrían: dos semanas sin ejecutarse ninguna se vieron igual que dos
 * semanas de normalidad.
 */
#[Route('/gestion/settings')]
#[IsGranted('ROLE_ADMIN')]
class SettingsController extends AbstractController
{
    public function __construct(
        private readonly CronTaskRegistry $cronTasks,
        private readonly CronRunRepository $cronRuns,
    ) {
    }

    /**
     * Lista los ajustes con su valor efectivo (override o default), agrupados
     * tal y como los declara el catálogo.
     */
    #[Route('/', name: 'settings_index', methods: ['GET'])]
    public function index(Request $request, AppSettings $settings): Response
    {
        // La salida de la última ejecución manual de un cron se guarda en sesión
        // (no en flash: es multilínea) y se consume una sola vez al mostrarla.
        $cronOutput = $request->getSession()->remove('cron_last_output');

        return $this->render('settings/index.html.twig', [
            'topics' => $this->topics($settings),
            'cron_output' => $cronOutput,
            'next_delivery' => self::nextDeliveryDay(new \DateTimeImmutable('today')),
        ]);
    }

    /**
     * Próximo día de reparto —el viernes de cesta— para los ejemplos de la
     * pantalla. Hoy mismo si ya es viernes. Es una referencia para ilustrar un
     * ajuste, no la fecha de reparto de ningún nodo.
     *
     * @param \DateTimeImmutable $today Hoy, a las 00:00.
     */
    private static function nextDeliveryDay(\DateTimeImmutable $today): \DateTimeImmutable
    {
        return $today->format('N') === '5' ? $today : $today->modify('next friday');
    }

    /**
     * Lanza un cron a mano. Toda la mecánica vive en {@see CronRunner}, que es
     * el mismo servicio que usa la pantalla de diagnóstico de envíos: antes cada
     * una tenía su copia del lanzador y su propia lista blanca.
     *
     * `mode=dry` previsualiza (--dry-run), `mode=resend` repite los avisos que
     * ya constan emitidos (para un correo que no llegó) y cualquier otro valor
     * es ejecución real. Los interruptores de email se siguen respetando también
     * en la ejecución manual: con el envío apagado, aquí tampoco sale correo.
     */
    #[Route('/cron/run', name: 'settings_cron_run', methods: ['POST'])]
    public function runCron(Request $request, CronRunner $runner): Response
    {
        if (!$this->isCsrfTokenValid('settings_cron_run', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
            return $this->redirectToRoute('settings_index');
        }

        $key = (string) $request->request->get('cron');
        if ($this->cronTasks->get($key) === null) {
            $this->addFlash('warning', 'Tarea desconocida.');
            return $this->redirectToRoute('settings_index');
        }

        // Esta pantalla es el SUSTITUTO del reloj mientras esté caído, así que su
        // ejecución real fuerza: congelar el listado un lunes tiene que funcionar
        // aunque la tarea programada esté pausada.
        $mode = match ($request->request->get('mode')) {
            'dry' => CronRunMode::Preview,
            'resend' => CronRunMode::Resend,
            default => CronRunMode::Forced,
        };
        $user = $this->getUser();

        $result = $runner->run($key, $mode, $user instanceof User ? $user->getEmail() : null);

        if ($result->blocked !== null) {
            $this->addFlash('warning', $result->blocked);
            return $this->redirectToRoute('settings_index');
        }

        $request->getSession()->set('cron_last_output', [
            'label' => $result->label . ($result->isPreview() ? ' (previsualización)' : ''),
            'command' => $result->command,
            'output' => $result->output,
            'ok' => $result->isSuccessful(),
        ]);
        $this->addFlash(
            $result->isSuccessful() ? 'success' : 'error',
            sprintf('Tarea «%s» ejecutada (código %d). Salida abajo.', $result->label, (int) $result->exitCode)
        );

        return $this->redirectToRoute('settings_index');
    }

    /**
     * Guarda toda la configuración de golpe. Los checkboxes no marcados no
     * viajan en el POST, así que cada booleano se persiste como "presente en
     * settings[] = encendido, ausente = apagado". Los enteros viajan siempre
     * (input number) y AppSettings los recorta a su rango al guardarlos.
     */
    #[Route('/', name: 'settings_save', methods: ['POST'])]
    public function save(Request $request, AppSettings $settings): Response
    {
        if (!$this->isCsrfTokenValid('settings_save', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('warning', 'Token de seguridad inválido.');
            return $this->redirectToRoute('settings_index');
        }

        $submitted = $request->request->all('settings');

        foreach (array_keys(AppSettings::BOOLEANS) as $name) {
            $settings->setBool($name, array_key_exists($name, $submitted));
        }
        foreach (array_keys(AppSettings::INTEGERS) as $name) {
            if (array_key_exists($name, $submitted)) {
                $settings->setInt($name, (int) $submitted[$name]);
            }
        }
        // La hora viaja como dos campos: settings[clave][h] y [m]. Se recortan
        // al rango y se normalizan a "HH:MM" con dos dígitos, así da igual que
        // lleguen "9", "99" o vacío: nunca sale un valor corrupto.
        foreach (array_keys(AppSettings::TIMES) as $name) {
            $parts = $submitted[$name] ?? null;
            if (is_array($parts) && isset($parts['h'], $parts['m'])) {
                $hour = max(0, min(23, (int) $parts['h']));
                $minute = max(0, min(59, (int) $parts['m']));
                $settings->setTime($name, sprintf('%02d:%02d', $hour, $minute));
            }
        }
        // Solo los STRINGS marcados 'general' se editan aquí; el resto (redirección de pruebas,
        // reply-to) viven en la pantalla de diagnóstico de envíos y no viajan en este form.
        foreach (AppSettings::STRINGS as $name => $definition) {
            if (($definition['general'] ?? false) && array_key_exists($name, $submitted)) {
                $settings->setString($name, (string) $submitted[$name]);
            }
        }

        $this->addFlash('success', 'Configuración guardada.');
        return $this->redirectToRoute('settings_index');
    }

    /**
     * Prefijo de clave de los interruptores que abren o cierran un módulo
     * entero. Van arriba de su tema, en "Módulo", porque de ellos depende
     * todo lo demás de la tarjeta.
     */
    private const MODULE_PREFIX = 'feature.';

    /**
     * Estados de una tarea que piden que alguien mire. Junto con "fuera de
     * plazo", alimentan el aviso de la cabecera y el punto del menú de temas.
     */
    private const ATTENTION_STATES = ['failed', 'unfinished'];

    /**
     * Reorganiza el catálogo por tema para la plantilla. Cada tema trae sus
     * ajustes repartidos en tres secciones: el módulo, los ajustes sueltos y
     * las tareas automáticas; los ajustes con `task` van dentro de su tarea.
     * Los temas sin ningún ajuste no salen.
     *
     * @return list<array{topic: SettingsTopic, modules: list<array<string, mixed>>, settings: list<array<string, mixed>>, tasks: list<array<string, mixed>>, attention: int, stalled: bool, count: int}>
     */
    private function topics(AppSettings $settings): array
    {
        $items = $this->catalogItems($settings);

        $attachedTo = [];
        foreach ($items as $item) {
            if ($item['task'] !== null) {
                $attachedTo[$item['task']][] = $item;
            }
        }

        $topics = [];
        foreach (SettingsTopic::cases() as $topic) {
            $own = array_values(array_filter(
                $items,
                static fn (array $item): bool => $item['topic'] === $topic && $item['task'] === null,
            ));
            if ($own === []) {
                continue;
            }

            $tasks = array_values(array_map(
                static fn (array $task): array => $task + ['attached' => $attachedTo[$task['name']] ?? []],
                array_filter($own, self::isTask(...)),
            ));
            $loose = array_values(array_filter($own, static fn (array $item): bool => !self::isTask($item)));

            $topics[] = [
                'topic' => $topic,
                'modules' => array_values(array_filter($loose, static fn (array $item): bool => str_starts_with($item['name'], self::MODULE_PREFIX))),
                'settings' => array_values(array_filter($loose, static fn (array $item): bool => !str_starts_with($item['name'], self::MODULE_PREFIX))),
                'tasks' => $tasks,
                'attention' => count(array_filter($tasks, static fn (array $task): bool => $task['needs_attention'])),
                // Si fallan TODAS a la vez, lo probable es que el planificador
                // esté parado: se dice una vez en el tema, no en cada fila.
                'stalled' => count($tasks) >= 2 && count(array_filter($tasks, static fn (array $task): bool => $task['overdue'])) === count($tasks),
                'count' => count(array_filter($items, static fn (array $item): bool => $item['topic'] === $topic)),
            ];
        }

        return $topics;
    }

    /**
     * ¿Es el interruptor de una tarea programada? Sólo las tareas llevan estado.
     *
     * @param array<string, mixed> $item Ajuste ya resuelto por {@see self::catalogItems()}.
     */
    private static function isTask(array $item): bool
    {
        return array_key_exists('state', $item);
    }

    /**
     * Todos los ajustes que se editan en esta pantalla, ya con su valor
     * efectivo (override o default). Cada uno lleva su `type` (bool, int,
     * time o string) para que la plantilla pinte el control que toca; las
     * tareas añaden además su estado y su última ejecución.
     *
     * @return list<array<string, mixed>>
     */
    private function catalogItems(AppSettings $settings): array
    {
        // Una sola query para las últimas ejecuciones de todas las tareas.
        $lastRuns = $this->cronRuns->findLastRunPerTask();
        $now = new \DateTimeImmutable();
        $items = [];

        foreach (AppSettings::BOOLEANS as $name => $definition) {
            $item = $this->baseItem('bool', $name, $definition, $settings->getBool($name));
            if (isset(AppSettings::CRONS[$name])) {
                $item += $this->taskState($name, $item['value'], $lastRuns[$name] ?? null, $now);
            }
            $items[] = $item;
        }
        foreach (AppSettings::INTEGERS as $name => $definition) {
            $items[] = $this->baseItem('int', $name, $definition, $settings->getInt($name)) + [
                'min' => $definition['min'],
                'max' => $definition['max'],
                'unit' => $definition['unit'],
            ];
        }
        foreach (AppSettings::TIMES as $name => $definition) {
            $items[] = $this->baseItem('time', $name, $definition, $settings->getTime($name));
        }
        // Sólo los STRINGS marcados 'general'; el resto (redirección de pruebas,
        // reply-to) viven en la pantalla de diagnóstico de envíos.
        foreach (AppSettings::STRINGS as $name => $definition) {
            if ($definition['general'] ?? false) {
                $items[] = $this->baseItem('string', $name, $definition, $settings->getString($name)) + [
                    'multiline' => $definition['multiline'] ?? false,
                ];
            }
        }

        return self::foldMergedSettings($items);
    }

    /**
     * Junta con su ajuste principal los que se editan como una sola decisión
     * (`merged_into`): «Hora del cierre» pasa a ser el `companion` de «Cierre
     * del plazo de cambios» y deja de salir como fila propia. Siguen siendo dos
     * campos distintos del formulario, así que se guardan igual que antes.
     *
     * @param list<array<string, mixed>> $items Ajustes ya resueltos.
     * @return list<array<string, mixed>>
     */
    private static function foldMergedSettings(array $items): array
    {
        $companions = [];
        foreach ($items as $item) {
            if ($item['merged_into'] !== null) {
                $companions[$item['merged_into']] = $item;
            }
        }

        return array_values(array_map(
            static fn (array $item): array => $item + ['companion' => $companions[$item['name']] ?? null],
            array_filter($items, static fn (array $item): bool => $item['merged_into'] === null),
        ));
    }

    /**
     * Lo común a cualquier ajuste del catálogo.
     *
     * La ayuda pierde el nombre del comando entre paréntesis, "(app:…)": es
     * un dato para quien programa, y en la pantalla sólo estorba a quien la
     * lee. El comando sigue a la vista en la salida de "Ejecutar ahora".
     *
     * @param array<string, mixed> $definition Entrada del catálogo.
     * @return array<string, mixed>
     */
    private function baseItem(string $type, string $name, array $definition, bool|int|string $value): array
    {
        return [
            'type' => $type,
            'name' => $name,
            'topic' => $definition['group'],
            'task' => $definition['task'] ?? null,
            'label' => $definition['label'],
            'example' => $definition['example'] ?? null,
            'warn' => $definition['warn'] ?? null,
            'merged_into' => $definition['merged_into'] ?? null,
            'help' => trim((string) preg_replace('/\s*\(app:[\w:-]+\)/', '', $definition['help'])),
            'value' => $value,
        ];
    }

    /**
     * Estado de una tarea programada: su comando y sus acciones, su cadencia y
     * qué pasó la última vez que corrió.
     *
     * El estado se resuelve aquí y no en la plantilla porque hace falta dos
     * veces: para pintar la tarea y para contar cuántas piden atención.
     *
     * @return array<string, mixed>
     */
    private function taskState(string $name, bool $enabled, ?CronRun $run, \DateTimeImmutable $now): array
    {
        $cron = AppSettings::CRONS[$name];
        // Con su propio interruptor apagado la tarea no corre nunca, así que
        // "sin registro" no es una anomalía que atender: es lo esperado.
        $state = match (true) {
            !$enabled => 'off',
            $run === null => 'unknown',
            !$run->isFinished() => 'unfinished',
            default => $run->getStatus(),
        };
        $overdue = $this->cronTasks->isOverdue($name, $run, $now);

        return [
            'command' => $cron['command'],
            'confirm' => $cron['confirm'],
            'dry' => $cron['dry'],
            // Ofrecen reenvío las que mandan correo, que son exactamente las que
            // piden confirmación (es lo que `confirm` significa) y las únicas
            // que declaran --resend. Que ambas cosas sigan yendo juntas lo
            // vigila CronManifestTest.
            'resend' => $cron['confirm'],
            'schedule' => $this->cronTasks->describeSchedule($name),
            'unmet_dependencies' => $this->cronTasks->unmetDependencies($name),
            'overdue' => $overdue,
            'overdue_for' => $overdue && $run !== null ? self::describeDays($run->getStartedAt(), $now) : null,
            'state' => $state,
            'needs_attention' => $overdue || in_array($state, self::ATTENTION_STATES, true),
            'last_run' => $run === null ? null : [
                'at' => $run->getStartedAt(),
                'age' => $this->cronTasks->describeAge($run->getStartedAt(), $now),
                // El origen crudo, no un booleano "¿a mano?": distinguir el tick
                // del crontab del hosting es justo el dato que hace falta.
                'trigger' => $run->getTriggerSource(),
                'detail' => $run->getDetail(),
            ],
        ];
    }

    /**
     * Días completos desde un momento, en palabras para la insignia «Atrasada»
     * ("3 días", "1 día"). Por debajo de un día no se afina: «menos de un día».
     *
     * @param \DateTimeImmutable $since Última ejecución.
     * @param \DateTimeImmutable $now   Referencia.
     */
    private static function describeDays(\DateTimeImmutable $since, \DateTimeImmutable $now): string
    {
        $days = intdiv(max(0, $now->getTimestamp() - $since->getTimestamp()), 86400);

        return match (true) {
            $days < 1 => 'menos de un día',
            $days === 1 => '1 día',
            default => sprintf('%d días', $days),
        };
    }
}
