<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Document\Handoff;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Webwerkwien\ContaoConshoBundle\Document\DbalDocumentStore;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentPdfInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Document\Handoff\HandingOverArchiver;
use Webwerkwien\ContaoConshoBundle\Document\Handoff\IssuedDocument;
use Webwerkwien\ContaoConshoBundle\Document\Handoff\IssuedDocumentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Document\Invoicing\ExternalDocument;
use Webwerkwien\ContaoConshoBundle\Document\Invoicing\InvoiceProviderInterface;
use Webwerkwien\ContaoConshoBundle\Document\Invoicing\InvoiceProviders;
use Webwerkwien\ContaoConshoBundle\Document\Invoicing\InvoicingPolicy;
use Webwerkwien\ContaoConshoBundle\Document\Invoicing\PendingDocument;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\SqliteWithoutRowLocks;
use Webwerkwien\ContaoConshoBundle\Tests\Document\Invoicing\FakeInvoiceProvider;

/**
 * Block R (R13): every issued document goes to the accounting modules after
 * archiving — with snapshot and PDF, once, and a module that fails holds up
 * neither the document nor the next module.
 */
class HandingOverArchiverTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $calls = [];

    private int $rendered = 0;

    protected function setUp(): void
    {
        $this->connection = SqliteWithoutRowLocks::connection();
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_document');
        $this->connection->insert('tl_consho_order', ['id' => 7, 'tstamp' => 1, 'shop' => 2, 'orderNumber' => 'WEB-00007', 'language' => 'de']);
        $this->connection->insert('tl_consho_document', [
            'id' => 3, 'pid' => 7, 'tstamp' => 1, 'shop' => 2, 'type' => 'invoice', 'documentNumber' => 'RE-00003',
            'issuedAt' => 1_790_000_000, 'payload' => json_encode(['formatVersion' => 10, 'eInvoice' => true]),
        ]);
    }

    public function testErstAblegenDannUebergebenMitAllemWasEinModulBraucht(): void
    {
        $received = null;
        $handler = $this->handler('buchhaltung', function (IssuedDocument $document) use (&$received): void {
            $received = $document;
        });

        $this->archiver([$handler])->archive(3);

        self::assertSame(['archive 3', 'buchhaltung RE-00003'], $this->calls);
        self::assertInstanceOf(IssuedDocument::class, $received);
        self::assertSame([3, 2, 7, DocumentType::Invoice, 1_790_000_000], [$received->id, $received->shopId, $received->orderId, $received->type, $received->issuedAt]);
        self::assertSame(['formatVersion' => 10, 'eInvoice' => true], $received->payload);

        // The PDF only on request, and only once.
        self::assertSame(0, $this->rendered);
        self::assertSame('%PDF-3', $received->pdf());
        self::assertSame('%PDF-3', $received->pdf());
        self::assertSame(1, $this->rendered);
    }

    public function testEinScheiterndesModulHaeltDasNaechsteNichtAuf(): void
    {
        $errors = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string|\Stringable $message) use (&$errors): void {
            $errors[] = (string) $message;
        });

        $failing = $this->handler('kaputt', static function (): void {
            throw new \RuntimeException('sevDesk antwortet nicht');
        });
        $working = $this->handler('zweites', static function (): void {
        });

        $this->archiver([$failing, $working], $logger)->archive(3);

        self::assertSame(['archive 3', 'kaputt RE-00003', 'zweites RE-00003'], $this->calls);
        self::assertCount(1, $errors);
        self::assertStringContainsString('RE-00003: sevDesk antwortet nicht', $errors[0]);
    }

    /**
     * dev#2: The delivery note is archived but not handed over — the modules
     * are promised invoice, correction and cancellation, and a document
     * without an amount books nothing.
     */
    public function testDerLieferscheinWirdAbgelegtAberNichtUebergeben(): void
    {
        $this->connection->insert('tl_consho_document', ['id' => 4, 'pid' => 7, 'tstamp' => 1, 'shop' => 2, 'type' => 'deliveryNote', 'documentNumber' => 'LS-00001', 'payload' => '{}']);
        $handler = $this->handler('buchhaltung', static function (): void {
        });

        $this->archiver([$handler])->archive(4);

        self::assertSame(['archive 4'], $this->calls);
    }

    public function testOhneModulWirdNichtsGelesen(): void
    {
        $this->connection->delete('tl_consho_document', ['id' => 3]);

        $this->archiver([])->archive(3);

        self::assertSame(['archive 3'], $this->calls);
    }

    public function testEinWeiterreichendesModulDesShopsBekommtConshoBelege(): void
    {
        // Block R (R19, R21): the numbers stay Consho's, the module passes them on.
        $provider = new FakeInvoiceProvider(issues: false);

        $this->archiver([], policy: $this->policy('fake_books', $provider))->archive(3);

        self::assertSame(['RE-00003'], array_map(static fn (IssuedDocument $d): string => $d->number, $provider->handedOver));
    }

    public function testEinSelbstAusstellendesModulBekommtConshosAltenBelegNicht(): void
    {
        // After the switch to the module, the cancellation of an older Consho invoice stays Consho's (R20).
        $provider = new FakeInvoiceProvider(issues: true);

        $this->archiver([], policy: $this->policy('fake_books', $provider))->archive(3);

        self::assertSame([], $provider->handedOver);
        self::assertSame(['archive 3'], $this->calls);
    }

    public function testEinWeiterreichendesModulBekommtDenLieferscheinNicht(): void
    {
        $this->connection->insert('tl_consho_document', ['id' => 4, 'pid' => 7, 'tstamp' => 1, 'shop' => 2, 'type' => 'deliveryNote', 'documentNumber' => 'LS-00001', 'payload' => '{}']);
        $provider = new FakeInvoiceProvider(issues: false);

        $this->archiver([], policy: $this->policy('fake_books', $provider))->archive(4);

        self::assertSame([], $provider->handedOver);
    }

    public function testEinModulDesShopsDasAuchAlsUebergabeAngemeldetIstBekommtDenBelegEinmal(): void
    {
        $both = new class extends \stdClass implements IssuedDocumentHandlerInterface, InvoiceProviderInterface {
            /** @var list<string> */
            public array $calls = [];

            public static function getName(): string
            {
                return 'fake_books';
            }

            public function label(): string
            {
                return 'Both';
            }

            public function issuesItself(int $shopId): bool
            {
                return false;
            }

            public function sendsItself(int $shopId): bool
            {
                return false;
            }

            public function issue(PendingDocument $document): ExternalDocument
            {
                throw new \LogicException('not called');
            }

            public function pdf(int $shopId, string $externalId): string|null
            {
                return null;
            }

            public function handOver(IssuedDocument $document): void
            {
                $this->calls[] = 'handOver';
            }

            public function handle(IssuedDocument $document): void
            {
                $this->calls[] = 'handle';
            }
        };

        $this->archiver([$both], policy: $this->policy('fake_books', $both))->archive(3);
        self::assertSame(['handOver'], $both->calls);

        // Another shop: the module is a plain handler there.
        $both->calls = [];
        $this->archiver([$both], policy: $this->policy('consho', $both))->archive(3);
        self::assertSame(['handle'], $both->calls);
    }

    public function testEinBelegDenNichtConshoAusstellteWirdNichtUebergeben(): void
    {
        $handler = $this->handler('buchhaltung', static function (): void {
        });

        foreach (['off', 'fake_books'] as $issuer) {
            $this->connection->update('tl_consho_document', ['issuer' => $issuer], ['id' => 3]);
            $this->calls = [];

            $this->archiver([$handler], policy: $this->policy('fake_books', new FakeInvoiceProvider(issues: false)))->archive(3);

            self::assertSame(['archive 3'], $this->calls, $issuer);
        }
    }

    private function policy(string $invoicing, InvoiceProviderInterface $provider): InvoicingPolicy
    {
        if (!$this->connection->createSchemaManager()->tablesExist(['tl_consho_shop'])) {
            DcaSchema::create($this->connection, 'tl_consho_shop');
            $this->connection->insert('tl_consho_shop', ['id' => 2, 'title' => 'Shop']);
        }

        $this->connection->update('tl_consho_shop', ['invoicing' => $invoicing], ['id' => 2]);

        return new InvoicingPolicy($this->connection, new InvoiceProviders(new ServiceLocator(['fake_books' => static fn () => $provider])));
    }

    /**
     * @param \Closure(IssuedDocument): void $body
     */
    private function handler(string $name, \Closure $body): IssuedDocumentHandlerInterface
    {
        $record = function (string $call): void {
            $this->calls[] = $call;
        };

        return new class($name, $body, $record) implements IssuedDocumentHandlerInterface {
            public function __construct(private readonly string $name, private readonly \Closure $body, private readonly \Closure $record)
            {
            }

            public function handle(IssuedDocument $document): void
            {
                ($this->record)($this->name.' '.$document->number);
                ($this->body)($document);
            }
        };
    }

    /**
     * @param list<IssuedDocumentHandlerInterface> $handlers
     */
    private function archiver(array $handlers, LoggerInterface|null $logger = null, InvoicingPolicy|null $policy = null): HandingOverArchiver
    {
        $calls = &$this->calls;
        $inner = $this->createMock(DocumentArchiverInterface::class);
        $inner->method('archive')->willReturnCallback(static function (int $id) use (&$calls): void {
            $calls[] = 'archive '.$id;
        });

        $pdfs = $this->createMock(DocumentPdfInterface::class);
        $pdfs->method('pdf')->willReturnCallback(function (int $id): array {
            ++$this->rendered;

            return ['pdf' => '%PDF-'.$id, 'fileName' => 're.pdf', 'fromArchive' => false, 'archiveProblem' => false, 'logoMissing' => false];
        });

        return new HandingOverArchiver($inner, $handlers, new DbalDocumentStore($this->connection, TrackedWritesFactory::create($this->connection)), $pdfs, $logger ?? $this->createMock(LoggerInterface::class), $policy);
    }
}
