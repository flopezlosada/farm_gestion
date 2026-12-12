<?php

namespace App\Tests\Controller;

use App\Entity\AccountantDelivery;
use App\Entity\AccountEntry;
use App\Entity\BudgetCategory;
use App\Entity\BudgetCategoryGroup;
use App\Entity\FinancialAccount;
use App\Entity\Provider;
use App\Entity\ReceivedInvoice;
use App\Entity\Setting;
use App\Repository\ReceivedInvoiceRepository;
use App\Service\Accounting\Closing\ClosedPeriods;
use App\Service\Accounting\Invoice\ExtractedInvoice;
use App\Service\Accounting\Invoice\InvoiceQuarter;
use App\Service\AppSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * La bandeja de facturas por HTTP, sin lectura automática (en los tests no hay
 * clave): que el módulo está detrás de su flag, que una factura subida se guarda y
 * espera, que se puede completar a mano y queda convertida en un apunte de gasto, y
 * que el documento sólo se sirve con permiso. Al confirmar, el proveedor se
 * reconoce por su CIF (o se da de alta) y el desglose de IVA queda en sus líneas.
 *
 * La lectura con Gemini se prueba aparte, sin red ({@see \App\Tests\Service\Accounting\Invoice\InvoiceReadQueueTest}).
 */
class ReceivedInvoiceControllerTest extends AbstractAuthenticatedTest
{
    /** CIF de la ferretería de las pruebas; tearDown borra el proveedor que cree. */
    private const TAX_ID = '51454945N';

    /** Facturas leídas que crean los tests de la cola; tearDown las borra. */
    private const QUEUE_FILES = ['atras.pdf', 'primera.pdf', 'segunda.pdf', 'tercera.pdf'];

    /** Cuenta de banco: la de los pagos que trae el extracto. */
    private ?FinancialAccount $account = null;

    /** Caja de efectivo: donde sí se anota un apunte nuevo desde la factura. */
    private ?FinancialAccount $cash = null;
    private ?BudgetCategoryGroup $group = null;
    private ?BudgetCategory $category = null;

    /** @var list<int> Apuntes creados a mano que no cuelgan de ninguna factura. */
    private array $extraEntries = [];

    /** @var list<int> Proveedores creados a mano, también los que no llevan CIF. */
    private array $providersToRemove = [];

    /** @var list<int> Trimestres dados por entregados; se quitan antes que nada, o la red no deja borrar. */
    private array $deliveries = [];

    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        foreach ($this->deliveries as $id) {
            if (($delivery = $em->find(AccountantDelivery::class, $id)) !== null) {
                $em->remove($delivery);
            }
        }
        $em->flush();
        static::getContainer()->get(ClosedPeriods::class)->reset();

        foreach ($em->getRepository(ReceivedInvoice::class)->findBy(['originalName' => ['factura-prueba.pdf', 'apuntes.txt', 'siguiente.pdf', ...self::QUEUE_FILES]]) as $invoice) {
            $entry = $invoice->getAccountEntry();
            $em->remove($invoice);
            if ($entry !== null) {
                $em->remove($entry);
            }
        }
        $em->flush();

        foreach ($this->extraEntries as $id) {
            if (($entry = $em->find(AccountEntry::class, $id)) !== null) {
                $em->remove($entry);
            }
        }
        $em->flush();

        foreach ($em->getRepository(Provider::class)->findBy(['taxId' => self::TAX_ID]) as $provider) {
            $em->remove($provider);
        }
        foreach ($this->providersToRemove as $id) {
            if (($provider = $em->find(Provider::class, $id)) !== null) {
                $em->remove($provider);
            }
        }
        $em->flush();

        foreach ([$this->category ? [BudgetCategory::class, $this->category->getId()] : null,
                  $this->group ? [BudgetCategoryGroup::class, $this->group->getId()] : null,
                  $this->account ? [FinancialAccount::class, $this->account->getId()] : null,
                  $this->cash ? [FinancialAccount::class, $this->cash->getId()] : null] as $ref) {
            if ($ref !== null && ($row = $em->find($ref[0], $ref[1])) !== null) {
                $em->remove($row);
                $em->flush();
            }
        }

        foreach ($em->getRepository(Setting::class)->findAll() as $setting) {
            $em->remove($setting);
        }
        $em->flush();

        parent::tearDown();
    }

    public function testConElFlagApagadoLaBandejaNoExiste(): void
    {
        $client = $this->createAuthenticatedClient();
        $client->request('GET', '/gestion/accounting/invoices');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    /**
     * Quien puede escribir recibe el formulario de subida y el script que copia los
     * ficheros a memoria al elegirlos (evita ERR_UPLOAD_FILE_CHANGED en el móvil); el
     * script apunta al formulario que existe.
     */
    public function testLaPantallaDeSubidaTraeElScriptQueCopiaLosFicheros(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();

        $crawler = $client->request('GET', '/gestion/accounting/invoices');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('form.inv-upload input[type=file][multiple]'));
        $this->assertStringContainsString('arrayBuffer()', $client->getResponse()->getContent());
    }

    /**
     * El ciclo entero sin lectura: se sube, espera en cola, se completa a mano y
     * acaba siendo un apunte de gasto (importe NEGATIVO) con el CIF en la factura,
     * que es lo que verá la gestoría.
     */
    public function testSubirCompletarAManoYConfirmarCreaElApunteDeGasto(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();

        $crawler = $client->request('GET', '/gestion/accounting/invoices');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="received_invoice_upload"]')->form();
        $form['received_invoice_upload[files]'][0]->upload($this->samplePdf());
        $client->submit($form);
        $this->assertResponseRedirects('/gestion/accounting/invoices');

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertNotNull($invoice, 'La subida no guardó la factura.');
        $this->assertSame(ReceivedInvoice::STATUS_PENDING, $invoice->getStatus(), 'Sin clave, la factura tiene que esperar en cola.');
        $this->assertSame(0, $invoice->getAttempts(), 'Sin clave no se debe gastar ningún intento.');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();

        $confirm = $crawler->filter('form[name="received_invoice_confirm"]')->form([
            'received_invoice_confirm[entry][date]' => '2026-03-05',
            'received_invoice_confirm[entry][account]' => (string) $this->cash->getId(),
            'received_invoice_confirm[entry][category]' => (string) $this->category->getId(),
            'received_invoice_confirm[entry][concept]' => 'Ferretería Torrelaguna · tornillería',
            'received_invoice_confirm[entry][direction]' => 'out',
            'received_invoice_confirm[entry][magnitude]' => '26.75',
            'received_invoice_confirm[entry][providerName]' => 'Ferretería Torrelaguna',
            'received_invoice_confirm[entry][invoiceNumber]' => '2232',
            'received_invoice_confirm[providerTaxId]' => ' 51454945-n ',
        ]);
        $client->submit($confirm);
        $this->assertResponseRedirects();

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $entry = $invoice->getAccountEntry();
        $this->assertInstanceOf(AccountEntry::class, $entry);
        $this->assertSame('-26.75', $entry->getAmount(), 'Una factura recibida es dinero que sale.');
        $this->assertSame('2232', $invoice->getInvoiceNumber());
        $this->assertSame(self::TAX_ID, $invoice->getProviderTaxId(), 'El CIF tecleado se guarda normalizado: así se compara.');
        $this->assertNotNull($invoice->getProvider(), 'Con CIF, la factura queda enlazada a su proveedor.');
        $this->assertSame('Ferretería Torrelaguna', $invoice->getProvider()->getName(), 'Un proveedor nuevo nace con el nombre del apunte.');
        $this->assertSame(self::TAX_ID, $invoice->getProvider()->getTaxId());
        $this->assertSame($invoice->getProvider()->getId(), $entry->getProvider()?->getId(), 'El pago queda con la ficha del proveedor.');

        // Ya anotada se enseña tal como quedó, sin formulario con que crear otro apunte.
        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $crawler->filter('form[name="received_invoice_confirm"]')->count(), 'Una factura anotada no se vuelve a confirmar.');
        $this->assertSelectorTextContains('body', 'Anotada en el libro');

        // Y un envío del formulario a destiempo no crea nada.
        $client->request('POST', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()), ['received_invoice_confirm' => []]);
        $this->assertResponseRedirects('/gestion/accounting/invoices');
        $this->assertSame($entry->getId(), $this->findInvoice('factura-prueba.pdf')->getAccountEntry()?->getId());
    }

    /**
     * Una factura de profesional: dos tipos de IVA y retención. Las líneas y la
     * retención se guardan, y el proveedor nuevo toma la dirección de la factura.
     */
    public function testConfirmarGuardaElDesgloseLaRetencionYLaDireccionDelProveedor(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $invoice = $this->uploadOne($client);

        $this->confirm($client, $invoice, [
            'providerAddress' => 'C/ Mayor 12',
            'providerPostalCode' => '28180',
            'providerTown' => 'Torrelaguna',
            'providerProvince' => 'Madrid',
            'taxLines' => [
                ['base' => '300.00', 'rate' => '21', 'taxAmount' => '63.00'],
                ['base' => '100.00', 'rate' => '10', 'taxAmount' => '10.00'],
            ],
            'withholding' => '45.00',
            'withholdingRate' => '15',
        ], '428.00');
        $this->assertResponseRedirects();

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $this->assertCount(2, $invoice->getTaxLines());
        $this->assertSame('63.00', $invoice->getTaxLines()->first()->getTaxAmount());
        $this->assertSame('45.00', $invoice->getWithholding());
        $this->assertSame(428.0, $invoice->totalFromBreakdown(), '300 + 63 + 100 + 10 − 45 de retención.');
        $this->assertSame('C/ Mayor 12', $invoice->getProvider()?->getAddress());
        $this->assertSame('28180', $invoice->getProvider()?->getPostalCode());
        $this->assertSame('Madrid', $invoice->getProvider()?->getProvince());
    }

    /**
     * Un proveedor que ya existe se elige en la lista y su ficha sólo se completa:
     * lo que tenga no lo pisa una factura (que puede traer la dirección de una
     * sucursal), y el apunte toma el nombre de la ficha, no el tecleado.
     */
    public function testUnProveedorElegidoSoloSeCompletaNuncaSePisa(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $known = $this->createProvider('Ferretería de siempre', self::TAX_ID, 'Plaza Mayor 1');

        $invoice = $this->uploadOne($client);
        $this->confirm($client, $invoice, [
            'provider' => (string) $known->getId(),
            'providerAddress' => 'Polígono Sur, nave 3',
            'providerTown' => 'Torrelaguna',
        ], '26.75');
        $this->assertResponseRedirects();

        $providers = $this->findProviders(self::TAX_ID);
        $this->assertCount(1, $providers, 'El mismo CIF no da de alta un segundo proveedor.');
        $this->assertSame('Ferretería de siempre', $providers[0]->getName(), 'El nombre de la ficha no se pisa.');
        $this->assertSame('Plaza Mayor 1', $providers[0]->getAddress(), 'La dirección de la ficha no se pisa.');
        $this->assertSame('Torrelaguna', $providers[0]->getTown(), 'Lo que faltaba sí se completa.');
        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame($providers[0]->getId(), $invoice->getProvider()?->getId());
        $this->assertSame('Ferretería de siempre', $invoice->getAccountEntry()?->getProviderName(), 'El apunte lleva el nombre de la ficha elegida.');
    }

    /**
     * Las últimas resueltas nombran al proveedor por su ficha, como la propia factura:
     * si la ficha se corrige después, la bandeja no se queda con el nombre de entonces.
     */
    public function testLasResueltasNombranAlProveedorPorSuFicha(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $known = $this->createProvider('Ferretería de siempre', self::TAX_ID, null);

        $invoice = $this->uploadOne($client);
        $this->confirm($client, $invoice, ['provider' => (string) $known->getId()], '26.75');
        $this->assertResponseRedirects();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->find(Provider::class, $known->getId())->setName('Ferretería Hermanos Gil, S.L.');
        $em->flush();

        $crawler = $client->request('GET', '/gestion/accounting/invoices');
        $this->assertResponseIsSuccessful();
        $link = $crawler->filter(sprintf('a[href="/gestion/accounting/invoices/%d"]', $invoice->getId()));
        $this->assertCount(1, $link);
        $this->assertSame('Ferretería Hermanos Gil, S.L.', trim($link->text()));
    }

    /**
     * Si el CIF leído es de un proveedor conocido, la revisión llega con él ya
     * elegido: lo normal es que baste con guardar.
     */
    public function testElProveedorDelCifLeidoLlegaElegido(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $known = $this->createProvider('Ferretería de siempre', self::TAX_ID, null);

        $invoice = $this->uploadOne($client);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->setProviderTaxId('ES' . self::TAX_ID);
        $em->flush();

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSame(
            (string) $known->getId(),
            $crawler->filter('select[name="received_invoice_confirm[provider]"] option[selected]')->attr('value'),
            'Leído con el prefijo ES del NIF-IVA, tiene que reconocerse igual.',
        );
    }

    /**
     * «Nuevo proveedor» con un CIF que ya es de otro no se guarda: ni duplica el
     * proveedor ni se enlaza a escondidas al que existe. Se pide elegirlo.
     */
    public function testUnNuevoConElCifDeOtroNoSeConfirma(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $this->createProvider('Ferretería de siempre', self::TAX_ID, null);

        $invoice = $this->uploadOne($client);
        $this->confirm($client, $invoice, ['provider' => ''], '26.75');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.csa-field__error', 'Ferretería de siempre');
        $this->assertSame(ReceivedInvoice::STATUS_PENDING, $this->findInvoice('factura-prueba.pdf')->getStatus());
        $this->assertCount(1, $this->findProviders(self::TAX_ID));
    }

    /**
     * Un proveedor antiguo sin CIF (los del comercio de la granja) recibe el de la
     * factura al elegirlo: así la siguiente ya se le reconoce sola.
     */
    public function testElegirUnProveedorSinCifLePoneElDeLaFactura(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $old = $this->createProvider('Ferretería antigua', null, null);

        $invoice = $this->uploadOne($client);
        $this->confirm($client, $invoice, ['provider' => (string) $old->getId()], '26.75');
        $this->assertResponseRedirects();

        $providers = $this->findProviders(self::TAX_ID);
        $this->assertCount(1, $providers);
        $this->assertSame($old->getId(), $providers[0]->getId());
    }

    /**
     * Si el pago ya está en el libro (lo trajo el extracto), la revisión lo propone ya
     * elegido y confirmar engancha la factura a ese apunte: no se crea otro y el gasto
     * no cuenta dos veces. El apunte del banco gana el proveedor y el nº de factura.
     */
    public function testUnPagoQueYaEstaEnElLibroSeEngancha(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        // Después de subir: cada petición reinicia el kernel y su EntityManager, y la
        // cuenta y la partida tienen que vivir en el mismo que guarda el apunte del banco.
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->markRead(ExtractedInvoice::fromArray([
            'fecha' => '2091-03-05', 'total' => 987.65, 'proveedor' => 'Ferretería Torrelaguna', 'numero_factura' => '2232',
        ]), 'test', $this->category, new \DateTimeImmutable());
        // Lo que trajo el banco cuatro días después: mismo importe, sin proveedor ni nº.
        $bank = (new AccountEntry())->setAccount($this->account)->setCategory($this->category)
            ->setDate(new \DateTimeImmutable('2091-03-09'))->setConcept('trf. ferreteria torrelaguna')->setAmount('-987.65');
        $em->persist($bank);
        $em->flush();
        $before = $em->getRepository(AccountEntry::class)->count([]);

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSame((string) $bank->getId(), $crawler->filter('input[name="received_invoice_confirm[match]"][checked]')->attr('value'), 'El pago del banco llega elegido.');

        $client->submit($crawler->filter('form[name="received_invoice_confirm"]')->form());
        $this->assertResponseRedirects();

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $this->assertSame($bank->getId(), $invoice->getAccountEntry()?->getId(), 'Enganchada al apunte del banco.');
        $this->assertSame($before, $em->getRepository(AccountEntry::class)->count([]), 'No se crea un segundo apunte.');
        $this->assertSame('-987.65', $invoice->getAccountEntry()->getAmount());
        $this->assertSame('trf. ferreteria torrelaguna', $invoice->getAccountEntry()->getConcept(), 'El concepto es del banco.');
        $this->assertSame('2232', $invoice->getAccountEntry()->getInvoiceNumber(), 'Lo que le faltaba lo completa la factura.');
    }

    /**
     * Una factura que llega cuando su trimestre (y el de su pago) ya se entregó a la
     * gestoría: se engancha al pago sin tocarlo, que se entregó tal cual, y va en el
     * paquete del trimestre de hoy. El aviso lo dice.
     */
    public function testUnaFacturaQueLlegaTardeVaAlPaqueteDeHoy(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->markRead(ExtractedInvoice::fromArray([
            'fecha' => '2091-03-05', 'total' => 987.65, 'proveedor' => 'Ferretería Torrelaguna', 'numero_factura' => '2232',
        ]), 'test', $this->category, new \DateTimeImmutable());
        $bank = (new AccountEntry())->setAccount($this->account)->setCategory($this->category)
            ->setDate(new \DateTimeImmutable('2091-03-09'))->setConcept('trf. ferreteria torrelaguna')->setAmount('-987.65');
        $em->persist($bank);
        $delivery = new AccountantDelivery(InvoiceQuarter::of(2091, 1), null, new \DateTimeImmutable('2091-04-03'));
        $em->persist($delivery);
        $em->flush();
        $this->deliveries[] = $delivery->getId();

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $client->submit($crawler->filter('form[name="received_invoice_confirm"]')->form());
        $this->assertResponseRedirects();
        $client->followRedirect();

        $today = new \DateTimeImmutable('today');
        $this->assertSelectorTextContains('body', sprintf('va en el paquete del %s', InvoiceQuarter::containing($today)->label()));
        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $this->assertSame($bank->getId(), $invoice->getAccountEntry()?->getId());
        $this->assertSame($today->format('Y-m-d'), $invoice->getBookedOn()?->format('Y-m-d'));
        $this->assertNull($invoice->getAccountEntry()->getInvoiceNumber(), 'El pago de un trimestre entregado no se toca.');
    }

    /**
     * Una factura que llega tarde y sin pago en el libro: el apunte se propone con
     * fecha de hoy, porque en su trimestre entregado no se puede guardar nada, y basta
     * con confirmar para anotarla.
     */
    public function testUnaFacturaTardiaSinPagoSeAnotaHoy(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->markRead(ExtractedInvoice::fromArray([
            'fecha' => '2091-03-05', 'total' => 987.65, 'proveedor' => 'Ferretería Torrelaguna', 'numero_factura' => '2233',
        ]), 'test', $this->category, new \DateTimeImmutable());
        $delivery = new AccountantDelivery(InvoiceQuarter::of(2091, 1), null, new \DateTimeImmutable('2091-04-03'));
        $em->persist($delivery);
        $em->flush();
        $this->deliveries[] = $delivery->getId();

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="received_invoice_confirm"]')->form();
        $form['received_invoice_confirm[entry][account]']->select((string) $this->cash->getId());
        $client->submit($form);
        $this->assertResponseRedirects();

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $this->assertSame($today, $invoice->getAccountEntry()?->getDate()?->format('Y-m-d'), 'El apunte va con fecha de hoy.');
        $this->assertSame($today, $invoice->getBookedOn()?->format('Y-m-d'));
    }

    /**
     * Un proveedor que cobra de una vez dos facturas deja un solo pago, por la suma: se
     * ofrece junto con la otra, al elegirlo se enganchan las dos y la ficha del apunte
     * las nombra. Al borrarlo, como era un pago por banco, siguen aceptadas y vuelven a
     * esperar su pago: lo revisado sigue valiendo.
     */
    public function testUnPagoDeVariasFacturasLasEnganchaTodas(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->markRead(ExtractedInvoice::fromArray([
            'fecha' => '2091-03-05', 'total' => 100, 'cif_proveedor' => self::TAX_ID, 'numero_factura' => 'F-1',
        ]), 'test', $this->category, new \DateTimeImmutable());
        $other = new ReceivedInvoice('siguiente.pdf', 'siguiente.pdf', 'application/pdf', ReceivedInvoice::SOURCE_WEB, null);
        $other->markRead(ExtractedInvoice::fromArray([
            'fecha' => '2091-03-20', 'total' => 30, 'cif_proveedor' => self::TAX_ID, 'numero_factura' => 'F-2',
        ]), 'test', $this->category, new \DateTimeImmutable());
        $em->persist($other);
        $bank = (new AccountEntry())->setAccount($this->account)->setCategory($this->category)
            ->setDate(new \DateTimeImmutable('2091-04-02'))->setConcept('trf. ferreteria marzo')->setAmount('-130.00');
        $em->persist($bank);
        $em->flush();
        $this->extraEntries[] = $bank->getId();

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSame((string) $bank->getId(), $crawler->filter('input[name="received_invoice_confirm[match]"][checked]')->attr('value'), 'El pago por la suma llega elegido.');
        $this->assertStringContainsString('junto con la factura F-2 (30,00 €)', $crawler->filter('form[name="received_invoice_confirm"]')->text());

        $client->submit($crawler->filter('form[name="received_invoice_confirm"]')->form());
        $this->assertResponseRedirects();
        foreach (['factura-prueba.pdf', 'siguiente.pdf'] as $name) {
            $paid = $this->findInvoice($name);
            $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $paid->getStatus(), $name);
            $this->assertSame($bank->getId(), $paid->getAccountEntry()?->getId(), $name . ' va al mismo pago.');
        }
        $this->assertSame('F-2', $this->findInvoice('siguiente.pdf')->getInvoiceNumber(), 'La otra conserva su número: no toma el del apunte.');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/entry/%d', $bank->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Este pago explica también F-2');
        $client->submit($crawler->filter(sprintf('form[action$="/entry/%d/delete"]', $bank->getId()))->form());
        foreach (['factura-prueba.pdf', 'siguiente.pdf'] as $name) {
            $this->assertTrue($this->findInvoice($name)->isAwaitingPayment(), $name . ' vuelve a esperar su pago al borrarlo.');
        }
    }

    /** Si quien revisa dice que es otro pago, se anota uno nuevo como siempre. */
    public function testOtroPagoCreaSuApunte(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        // Después de subir: cada petición reinicia el kernel y su EntityManager, y la
        // cuenta y la partida tienen que vivir en el mismo que guarda el apunte del banco.
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = $em->find(ReceivedInvoice::class, $invoice->getId());
        $invoice->markRead(ExtractedInvoice::fromArray(['fecha' => '2091-03-05', 'total' => 987.65]), 'test', $this->category, new \DateTimeImmutable());
        $bank = (new AccountEntry())->setAccount($this->account)->setCategory($this->category)
            ->setDate(new \DateTimeImmutable('2091-03-09'))->setConcept('otro pago igual')->setAmount('-987.65');
        $em->persist($bank);
        $em->flush();
        $this->extraEntries[] = $bank->getId();

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $form = $crawler->filter('form[name="received_invoice_confirm"]')->form();
        $form['received_invoice_confirm[match]']->select('');
        $form['received_invoice_confirm[entry][account]']->select((string) $this->cash->getId());
        $client->submit($form);
        $this->assertResponseRedirects();

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertNotNull($invoice->getAccountEntry());
        $this->assertNotSame($bank->getId(), $invoice->getAccountEntry()->getId(), 'Un apunte nuevo, no el del banco.');
    }

    /**
     * Al confirmar se salta a la siguiente ya leída, y el aviso lo dice: habla de la
     * anterior mientras la pantalla enseña otra, y sin decirlo parece que no se guardó.
     */
    public function testAlConfirmarPasaALaSiguienteYElAvisoLoDice(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $next = new ReceivedInvoice('siguiente.pdf', 'siguiente.pdf', 'application/pdf', ReceivedInvoice::SOURCE_WEB, null);
        $next->markRead(ExtractedInvoice::fromArray(['fecha' => '2026-03-06', 'total' => 12.5]), 'test', $this->category, new \DateTimeImmutable());
        $em->persist($next);
        $em->flush();

        $this->confirm($client, $invoice, [], '26.75');

        $this->assertResponseRedirects(sprintf('/gestion/accounting/invoices/%d', $next->getId()));
        $client->followRedirect();
        $this->assertSelectorTextContains('.csa-alerts', 'Anotado: Ferretería Torrelaguna · tornillería.');
        $this->assertSelectorTextContains('.csa-alerts', 'Ahora tienes delante la siguiente sin validar (es la última).');
    }

    /**
     * Al confirmar se sigue por la que venía detrás, no se vuelve a la primera: la que
     * se dejó atrás a propósito (una aún sin pagar) no sale una y otra vez.
     */
    public function testAlConfirmarSigueDetrasYNoVuelveALaQueSeDejoAtras(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $behind = $this->persistRead('atras.pdf');
        $invoice = $this->uploadOne($client);
        $next = $this->persistRead('siguiente.pdf');

        $this->confirm($client, $invoice, [], '26.75');

        $this->assertResponseRedirects(sprintf('/gestion/accounting/invoices/%d', $next->getId()), null, sprintf('No vuelve a la %d, que se dejó atrás.', $behind->getId()));
    }

    /** Desde una factura se va a la anterior y a la siguiente por revisar, y se ve cuántas quedan. */
    public function testLaRevisionLlevaALaAnteriorYALaSiguiente(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $first = $this->persistRead('primera.pdf');
        $second = $this->persistRead('segunda.pdf');
        $third = $this->persistRead('tercera.pdf');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $second->getId()));

        $this->assertResponseIsSuccessful();
        // Puede haber otras en la bandeja (de antes, con id menor): el puesto se cuenta
        // con ellas, y las tres de la prueba van seguidas al final.
        $total = \count(array_filter(
            static::getContainer()->get(ReceivedInvoiceRepository::class)->findOpen(),
            static fn (ReceivedInvoice $i): bool => $i->getStatus() !== ReceivedInvoice::STATUS_PENDING,
        ));
        $nav = $crawler->filter('nav.inv-nav');
        $this->assertStringContainsString(sprintf('Factura %d de %d por revisar', $total - 1, $total), $nav->text());
        $links = $nav->filter('a')->each(static fn ($a): string => (string) $a->attr('href'));
        $this->assertSame([
            sprintf('/gestion/accounting/invoices/%d', $first->getId()),
            sprintf('/gestion/accounting/invoices/%d', $third->getId()),
        ], $links);
    }

    /**
     * Pagada por banco, se acepta sin apunte: el pago llegará con el extracto, y
     * anotarlo aquí lo contaría dos veces. Queda aceptada, esperando el pago, con la
     * partida y el importe revisados. Sin apunte nada la sitúa en su trimestre, así
     * que la fecha de la factura es obligatoria.
     */
    public function testUnPagoPorBancoSeAceptaSinApunteYEsperaSuPago(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);
        $this->createCatalogue();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $before = $em->getRepository(AccountEntry::class)->count([]);
        $values = [
            'received_invoice_confirm[entry][date]' => '2026-03-05',
            'received_invoice_confirm[entry][account]' => (string) $this->account->getId(),
            'received_invoice_confirm[entry][category]' => (string) $this->category->getId(),
            'received_invoice_confirm[entry][concept]' => 'Ferretería Torrelaguna · tornillería',
            'received_invoice_confirm[entry][direction]' => 'out',
            'received_invoice_confirm[entry][magnitude]' => '26.75',
            'received_invoice_confirm[entry][providerName]' => 'Ferretería Torrelaguna',
            'received_invoice_confirm[entry][invoiceNumber]' => '2232',
        ];

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $client->submit($crawler->filter('form[name="received_invoice_confirm"]')->form($values));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Pon la fecha de la factura');
        $this->assertTrue($this->findInvoice('factura-prueba.pdf')->isOpen(), 'Sin fecha no se acepta.');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $client->submit($crawler->filter('form[name="received_invoice_confirm"]')->form($values + [
            'received_invoice_confirm[invoiceDate]' => '2026-03-04',
        ]));
        $this->assertResponseRedirects();

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_CONFIRMED, $invoice->getStatus());
        $this->assertTrue($invoice->isAwaitingPayment());
        $this->assertNull($invoice->getAccountEntry(), 'No se crea apunte: lo traerá el extracto.');
        $this->assertSame($before, $em->getRepository(AccountEntry::class)->count([]));
        $this->assertSame($this->category->getId(), $invoice->getCategory()?->getId(), 'Guarda la partida que llevará el pago.');
        $this->assertSame('26.75', $invoice->getTotal());
        $this->assertSame('2026-03-04', $invoice->getInvoiceDate()?->format('Y-m-d'));
        $this->assertSame('2232', $invoice->getInvoiceNumber());

        $client->request('GET', '/gestion/accounting/invoices');
        $this->assertSelectorTextContains('body', 'Esperando el pago');
    }

    /**
     * Una factura que espera su pago y el pago ya está en el libro (anotado antes, o
     * entero y partido después): la ficha lo propone y «Es éste» la engancha.
     */
    public function testUnaFacturaQueEsperaSeEnganchaAUnApunteQueYaExiste(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $invoice = $this->awaitingInvoice('26.75', '2026-03-04');
        $payment = $this->payment('2026-03-09', '-26.75', 'TRF. FERRETERIA TORRELAGUNA');
        $other = $this->payment('2026-03-09', '-30.00', 'OTRO PAGO');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertSelectorTextContains('#pago', '¿El pago ya está anotado?');
        $this->assertSelectorTextContains('body', 'TRF. FERRETERIA TORRELAGUNA');
        $this->assertSelectorTextNotContains('body', 'OTRO PAGO');

        // Uno que no es del importe no se engancha aunque llegue en el formulario.
        $form = $this->linkForm($crawler, $payment);
        $form['entry']->setValue((string) $other->getId());
        $client->submit($form);
        $client->followRedirect();
        $this->assertSelectorTextContains('body', 'ya no puede ser el pago de esta factura');
        $this->assertTrue($this->findInvoice('factura-prueba.pdf')->isAwaitingPayment());

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $client->submit($this->linkForm($crawler, $payment));
        $client->followRedirect();
        $this->assertSelectorTextContains('body', 'Enganchada');
        $linked = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame($payment->getId(), $linked->getAccountEntry()?->getId());
        $this->assertSame('2232', $linked->getAccountEntry()?->getInvoiceNumber(), 'el apunte toma el número de la factura');
    }

    /** El «Es éste» de ese apunte en la ficha de la factura. */
    private function linkForm(Crawler $crawler, AccountEntry $payment): Form
    {
        return $crawler->filter(sprintf('form[action$="/link-payment"] input[name="entry"][value="%d"]', $payment->getId()))->closest('form')->form();
    }

    /** Una factura aceptada que espera su pago por banco, sin apunte. */
    private function awaitingInvoice(string $total, string $date): ReceivedInvoice
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = new ReceivedInvoice('factura-prueba.pdf', 'factura-prueba.pdf', 'application/pdf', ReceivedInvoice::SOURCE_WEB, null);
        $invoice->markRead(ExtractedInvoice::fromArray([
            'fecha' => $date, 'total' => (float) $total, 'proveedor' => 'Ferretería Torrelaguna', 'numero_factura' => '2232',
        ]), 'test', null, new \DateTimeImmutable());
        $invoice->acceptUnpaid($this->category, $total, null, 'Ferretería Torrelaguna', '2232');
        $em->persist($invoice);
        $em->flush();

        return $invoice;
    }

    /** Un apunte en el banco de la prueba, sin factura; tearDown lo borra. */
    private function payment(string $date, string $amount, string $concept): AccountEntry
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $entry = (new AccountEntry())->setAccount($em->find(FinancialAccount::class, $this->account->getId()))
            ->setCategory($em->find(BudgetCategory::class, $this->category->getId()))
            ->setDate(new \DateTimeImmutable($date))->setAmount($amount)->setConcept($concept);
        $em->persist($entry);
        $em->flush();
        $this->extraEntries[] = $entry->getId();

        return $entry;
    }

    /** Una línea de IVA a medias no deja confirmar: la gestoría la necesita entera. */
    public function testUnaLineaDeIvaIncompletaNoSeConfirma(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $invoice = $this->uploadOne($client);

        $this->confirm($client, $invoice, ['taxLines' => [['base' => '22.11', 'rate' => '', 'taxAmount' => '4.64']]], '26.75');

        $this->assertResponseIsSuccessful();
        $this->assertSame(ReceivedInvoice::STATUS_PENDING, $this->findInvoice('factura-prueba.pdf')->getStatus());
    }

    /**
     * El apunte de una factura enseña el documento en su ficha y lleva el clip en el
     * libro. Si se borra, la factura no se pierde: vuelve a la bandeja.
     */
    public function testElApunteEnseñaSuFacturaYAlBorrarloVuelveALaBandeja(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $this->createCatalogue();
        $invoice = $this->uploadOne($client);
        $this->confirm($client, $invoice, [], '26.75');

        $entry = $this->findInvoice('factura-prueba.pdf')->getAccountEntry();
        $crawler = $client->request('GET', sprintf('/gestion/accounting/entry/%d', $entry->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter(sprintf('iframe[src*="/invoices/%d/file"]', $invoice->getId())), 'La ficha del apunte enseña la factura.');

        $crawler = $client->request('GET', '/gestion/accounting/ledger?account=' . $this->cash->getId());
        $this->assertCount(1, $crawler->filter('.fa-paperclip'), 'En el libro, el apunte con factura lleva el clip.');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/entry/%d', $entry->getId()));
        $client->submit($crawler->filter(sprintf('form[action$="/entry/%d/delete"]', $entry->getId()))->form());

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertNull($invoice->getAccountEntry());
        $this->assertTrue($invoice->isOpen(), 'Sin apunte, la factura vuelve a la bandeja en vez de quedarse confirmada y escondida.');
    }

    /** Descartar aparta la factura sin anotar nada, y sin borrar el documento. */
    public function testDescartarApartaLaFacturaSinCrearApunte(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $client->submit($crawler->filter(sprintf('form[action$="/invoices/%d/discard"]', $invoice->getId()))->form());

        $invoice = $this->findInvoice('factura-prueba.pdf');
        $this->assertSame(ReceivedInvoice::STATUS_DISCARDED, $invoice->getStatus());
        $this->assertNull($invoice->getAccountEntry());

        $client->request('GET', sprintf('/gestion/accounting/invoices/%d/file', $invoice->getId()));
        $this->assertResponseIsSuccessful();

        // Descartada no desaparece: sale entre las últimas resueltas y tiene su ficha.
        $crawler = $client->request('GET', '/gestion/accounting/invoices');
        $this->assertSame(1, $crawler->filter(sprintf('a[href$="/invoices/%d"]', $invoice->getId()))->count());
        $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Descartada');
    }

    /**
     * El documento se enseña dentro de la página de revisión: tiene que permitir el
     * marco del mismo sitio (con el DENY general, el navegador lo dejaría en blanco).
     */
    public function testElDocumentoSeSirveParaEnseñarloEnLaPropiaPagina(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $invoice = $this->uploadOne($client);

        $client->request('GET', sprintf('/gestion/accounting/invoices/%d/file', $invoice->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSame('SAMEORIGIN', $client->getResponse()->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('inline', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }

    /** Lo que no es una factura (un .txt) no se guarda. */
    public function testUnFormatoNoAdmitidoSeRechaza(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();

        $path = sys_get_temp_dir() . '/apuntes.txt';
        file_put_contents($path, "esto no es una factura\n");

        $crawler = $client->request('GET', '/gestion/accounting/invoices');
        $form = $crawler->filter('form[name="received_invoice_upload"]')->form();
        $form['received_invoice_upload[files]'][0]->upload($path);
        $client->submit($form);

        $this->assertResponseRedirects('/gestion/accounting/invoices');
        $this->assertNull($this->findInvoice('apuntes.txt'));
    }

    /** Quien sólo puede ver la contabilidad no puede subir facturas. */
    public function testSinPermisoDeEscrituraNoSePuedeSubir(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles(['ROLE_GESTION_CONTABILIDAD']));
        $this->enableModule();

        $client->request('POST', '/gestion/accounting/invoices/upload');

        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }

    /**
     * El mismo fichero subido dos veces: la revisión de cualquiera de las dos avisa de
     * la otra; descartada una, la otra ya no avisa.
     */
    public function testElMismoFicheroSubidoDosVecesAvisa(): void
    {
        $client = $this->createAuthenticatedClient();
        $this->enableModule();
        $first = $this->uploadOne($client);
        $second = $this->uploadOne($client);
        $this->assertNotSame($first->getId(), $second->getId());
        $this->assertNotNull($second->getFileHash());
        $this->assertSame($first->getFileHash(), $second->getFileHash());

        $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $second->getId()));
        $this->assertSelectorTextContains('body', 'este mismo fichero ya entró como «factura-prueba.pdf»');

        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $first->getId()));
        $client->submit($crawler->filter(sprintf('form[action="/gestion/accounting/invoices/%d/discard"]', $first->getId()))->form());
        $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $second->getId()));
        $this->assertSelectorTextNotContains('body', 'este mismo fichero ya entró');
    }

    /**
     * Una factura ya leída, lista para revisar.
     *
     * @param string $name Nombre del fichero.
     */
    private function persistRead(string $name): ReceivedInvoice
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $invoice = new ReceivedInvoice($name, $name, 'application/pdf', ReceivedInvoice::SOURCE_WEB, null);
        // Sin partida propuesta: puede crearse antes de una subida, que reinicia el
        // kernel, y la partida de createCatalogue ya no sería de este EntityManager.
        $invoice->markRead(ExtractedInvoice::fromArray(['fecha' => '2026-03-06', 'total' => 12.5]), 'test', null, new \DateTimeImmutable());
        $em->persist($invoice);
        $em->flush();

        return $invoice;
    }

    private function uploadOne($client): ReceivedInvoice
    {
        $crawler = $client->request('GET', '/gestion/accounting/invoices');
        $form = $crawler->filter('form[name="received_invoice_upload"]')->form();
        $form['received_invoice_upload[files]'][0]->upload($this->samplePdf());
        $client->submit($form);

        return $this->findInvoice('factura-prueba.pdf');
    }

    /**
     * Confirma una factura enviando el formulario de revisión con un apunte de gasto
     * válido y los campos de factura que se pidan. Va por petición directa y no por
     * el formulario del crawler porque las líneas de IVA nuevas las añade el
     * JavaScript y el crawler sólo conoce los campos pintados.
     *
     * @param array<string, mixed> $invoiceFields Campos de la factura (taxLines, withholding…).
     * @param string               $amount        Importe pagado.
     */
    private function confirm($client, ReceivedInvoice $invoice, array $invoiceFields, string $amount): void
    {
        $crawler = $client->request('GET', sprintf('/gestion/accounting/invoices/%d', $invoice->getId()));
        $form = $crawler->filter('form[name="received_invoice_confirm"]')->form();
        $values = $form->getPhpValues();

        $values['received_invoice_confirm'] = array_replace($values['received_invoice_confirm'], [
            'providerTaxId' => self::TAX_ID,
        ], $invoiceFields);
        $values['received_invoice_confirm']['entry'] = array_replace($values['received_invoice_confirm']['entry'], [
            'date' => '2026-03-05',
            'account' => (string) $this->cash->getId(),
            'category' => (string) $this->category->getId(),
            'concept' => 'Ferretería Torrelaguna · tornillería',
            'direction' => 'out',
            'magnitude' => $amount,
            'providerName' => 'Ferretería Torrelaguna',
            'invoiceNumber' => '2232',
        ]);

        $client->request('POST', $form->getUri(), $values);
    }

    private function createProvider(string $name, ?string $taxId, ?string $address): Provider
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $provider = (new Provider())->setName($name)->setTaxId($taxId)->setAddress($address);
        $em->persist($provider);
        $em->flush();
        $this->providersToRemove[] = $provider->getId();

        return $provider;
    }

    /**
     * @return list<Provider>
     */
    private function findProviders(string $taxId): array
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(Provider::class)->findBy(['taxId' => $taxId]);
    }

    private function createCatalogue(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $suffix = bin2hex(random_bytes(3));

        $this->account = (new FinancialAccount())
            ->setName('Banco de prueba ' . $suffix)
            ->setKind(FinancialAccount::KIND_BANK)
            ->setOpeningBalance('0.00')
            ->setOpeningDate(new \DateTimeImmutable('2026-01-01'))
            ->setActive(true)
            ->setSortOrder(99);
        $this->cash = (new FinancialAccount())
            ->setName('Caja de prueba ' . $suffix)
            ->setKind(FinancialAccount::KIND_CASH)
            ->setOpeningBalance('0.00')
            ->setOpeningDate(new \DateTimeImmutable('2026-01-01'))
            ->setActive(true)
            ->setSortOrder(99);
        $this->group = (new BudgetCategoryGroup())->setName('GASTOS PRUEBA ' . $suffix)->setKind(BudgetCategoryGroup::KIND_EXPENSE)->setSortOrder(99);
        $this->category = (new BudgetCategory())->setGroup($this->group)->setName('Ferretería')->setSortOrder(1);

        $em->persist($this->account);
        $em->persist($this->cash);
        $em->persist($this->group);
        $em->persist($this->category);
        $em->flush();
    }

    private function findInvoice(string $originalName): ?ReceivedInvoice
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(ReceivedInvoice::class)->findOneBy(['originalName' => $originalName], ['id' => 'DESC']);
    }

    /** Un PDF mínimo pero real: el formato se comprueba por el contenido. */
    private function samplePdf(): string
    {
        $path = sys_get_temp_dir() . '/factura-prueba.pdf';
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return $path;
    }

    private function enableModule(): void
    {
        static::getContainer()->get(AppSettings::class)->setBool(AppSettings::FEATURE_CONTABILIDAD, true);
    }
}
