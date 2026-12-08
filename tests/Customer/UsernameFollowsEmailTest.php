<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\DataContainer;
use Contao\FrontendUser;
use Contao\Module;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationUsername;
use Webwerkwien\ContaoConshoBundle\Customer\UsernameFollowsEmail;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * KK-6: the address is the login — a changed address in "Persönliche Daten"
 * becomes the new login, where the username was the old address.
 */
final class UsernameFollowsEmailTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $warnings = [];

    private Session $session;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        $this->connection->insert('tl_member', ['id' => 5, 'username' => 'alt@example.org', 'email' => 'alt@example.org']);
    }

    public function testDerBenutzernameFolgtDerNeuenAdresse(): void
    {
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');
        $sessionId = $this->changeEmail($user, 'neu@example.org');

        self::assertSame('neu@example.org', $this->username(5));
        self::assertSame('neu@example.org', $user->username, 'the signed-in user is refreshed by its username');
        self::assertNotSame($sessionId, $this->session->getId(), 'new session ID, as Contao does for a changed username');
        self::assertSame([], $this->warnings);
    }

    public function testGrossKleinschreibungDesAltenBenutzernamensZaehltNicht(): void
    {
        $this->connection->update('tl_member', ['username' => 'Alt@Example.org'], ['id' => 5]);

        $this->changeEmail($this->user(5, 'Alt@Example.org', 'alt@example.org'), 'neu@example.org');

        self::assertSame('neu@example.org', $this->username(5));
    }

    public function testEinGewaehlterBenutzernameBleibt(): void
    {
        $this->connection->update('tl_member', ['username' => 'kunde'], ['id' => 5]);
        $user = $this->user(5, 'kunde', 'alt@example.org');

        $this->changeEmail($user, 'neu@example.org');

        self::assertSame('kunde', $this->username(5));
        self::assertSame('kunde', $user->username);
    }

    public function testUnveraenderteAdresseAendertNichts(): void
    {
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');
        $sessionId = $this->changeEmail($user, 'alt@example.org');

        self::assertSame('alt@example.org', $this->username(5));
        self::assertSame($sessionId, $this->session->getId());
    }

    public function testAdresseIstBenutzernameEinesAnderenKontosAlterBleibtMitWarnung(): void
    {
        $this->connection->insert('tl_member', ['id' => 4, 'username' => 'Neu@example.org', 'email' => 'x@example.net']);
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');

        $this->changeEmail($user, 'neu@example.org');

        self::assertSame('alt@example.org', $this->username(5));
        self::assertSame('alt@example.org', $user->username);
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('member 5 stays the old e-mail address: its e-mail address is the username of another account.', $this->warnings[0]);
    }

    /**
     * The hook carries out only what was saved: a member whose address is
     * not the remembered one keeps the username.
     */
    public function testNurDieGespeicherteAdresseZaehlt(): void
    {
        $listener = $this->listener();
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');
        $listener->remember('neu@example.org', $user);

        $listener->apply($user, [], $this->createMock(Module::class));

        self::assertSame('alt@example.org', $this->username(5));
    }

    /**
     * A form that failed after the callback never reaches the hook. When the
     * member saves again without changing the address, the old change must
     * not come back.
     */
    public function testEinGescheitertesFormularWirktNichtNach(): void
    {
        $listener = $this->listener();
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');
        $listener->remember('neu@example.org', $user);

        // Next save, address unchanged, form saved.
        $listener->remember('alt@example.org', $user);
        $user->email = 'neu@example.org';
        $listener->apply($user, [], $this->createMock(Module::class));

        self::assertSame('alt@example.org', $this->username(5));
    }

    /**
     * Long-running workers reset services between requests: nothing
     * remembered survives that.
     */
    public function testNachDemZuruecksetzenIstNichtsVorgemerkt(): void
    {
        $listener = $this->listener();
        $user = $this->user(5, 'alt@example.org', 'alt@example.org');
        $listener->remember('neu@example.org', $user);

        $listener->reset();
        $user->email = 'neu@example.org';
        $listener->apply($user, [], $this->createMock(Module::class));

        self::assertSame('alt@example.org', $this->username(5));
    }

    /**
     * ModuleRegistration calls the same save callback as `($value, null)`.
     * A registration must go through untouched.
     */
    public function testDieRegistrierungRuftMitNullAuf(): void
    {
        $listener = $this->listener();

        self::assertSame('neu@example.org', $listener->remember('neu@example.org', null));
    }

    /**
     * In the back end the operator sees username and address and decides.
     */
    public function testImBackendNichts(): void
    {
        $listener = $this->listener();
        $dc = $this->createMock(DataContainer::class);

        self::assertSame('neu@example.org', $listener->remember('neu@example.org', $dc));

        $user = $this->user(5, 'alt@example.org', 'neu@example.org');
        $listener->apply($user, [], $this->createMock(Module::class));

        self::assertSame('alt@example.org', $this->username(5));
    }

    /**
     * Runs the two steps the way ModulePersonalData does: the save callback
     * while the user still carries the old address, then the new value on the
     * user, then the hook. Returns the session ID from before.
     */
    private function changeEmail(FrontendUser $user, string $email): string
    {
        $listener = $this->listener();
        $sessionId = $this->session->getId();

        $value = $listener->remember($email, $user);
        self::assertSame($email, $value, 'the callback passes the value on');

        $user->email = $email;
        $this->connection->update('tl_member', ['email' => $email], ['id' => (int) $user->id]);
        $listener->apply($user, ['email' => $email], $this->createMock(Module::class));

        return $sessionId;
    }

    private function listener(): UsernameFollowsEmail
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();

        $request = Request::create('https://shop.example.com/mein-konto', 'POST');
        $request->setSession($this->session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $logger = new class(function (string $line): void { $this->warnings[] = $line; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)((string) $message);
            }
        };

        return new UsernameFollowsEmail(new RegistrationUsername($this->connection), $requestStack, $logger);
    }

    private function user(int $id, string $username, string $email): FrontendUser
    {
        $user = (new \ReflectionClass(FrontendUser::class))->newInstanceWithoutConstructor();
        $user->id = $id;
        $user->username = $username;
        $user->email = $email;

        return $user;
    }

    private function username(int $id): mixed
    {
        return $this->connection->fetchOne('SELECT username FROM tl_member WHERE id = ?', [$id]);
    }
}
