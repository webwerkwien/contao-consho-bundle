<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\FrontendUser;
use Contao\Module;
use Contao\ModuleModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationActivation;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationLogin;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationUsername;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * KK-5: an account opened at once is signed in at once — no second step
 * between registering and buying.
 */
final class RegistrationLoginTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        $this->connection->insert('tl_member', ['id' => 5, 'username' => 'kunde@example.org', 'email' => 'kunde@example.org', 'login' => 1]);
    }

    public function testMitSofortFreischaltungWirdAngemeldet(): void
    {
        $user = $this->createMock(FrontendUser::class);

        $users = $this->createMock(UserProviderInterface::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->with('kunde@example.org')->willReturn($user);

        $security = $this->createMock(Security::class);
        $security->expects(self::once())->method('login')->with($user, RegistrationLogin::AUTHENTICATOR, RegistrationLogin::FIREWALL);

        $this->hook($security, $users, atOnce: true);

        self::assertSame([], $this->warnings);
    }

    /**
     * Waiting for a confirmation or for the operator: nothing to sign into.
     */
    public function testOhneSofortFreischaltungKeineAnmeldung(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('login');

        $users = $this->createMock(UserProviderInterface::class);
        $users->expects(self::never())->method('loadUserByIdentifier');

        $this->hook($security, $users, atOnce: false);
    }

    /**
     * A module that does not allow logging in: no attempt, and no warning on
     * every registration.
     */
    public function testOhneAnmeldeerlaubnisKeinVersuchUndKeineWarnung(): void
    {
        $this->connection->update('tl_member', ['login' => 0], ['id' => 5]);

        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('login');

        $this->hook($security, $this->createMock(UserProviderInterface::class), atOnce: true);

        self::assertSame([], $this->warnings);
    }

    /**
     * Anything unexpected — wiring, a listener — is logged and does not turn
     * the finished registration into an error page.
     */
    public function testEinUnerwarteterFehlerWirdProtokolliertUndNichtWeitergereicht(): void
    {
        $users = $this->createMock(UserProviderInterface::class);
        $users->method('loadUserByIdentifier')->willThrowException(new \RuntimeException('Database gone.'));

        $this->hook($this->createMock(Security::class), $users, atOnce: true);

        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('RuntimeException', $this->warnings[0]);
        self::assertStringContainsString('Database gone.', $this->warnings[0]);
    }

    /**
     * No username, nobody to load: RegistrationUsername has logged why.
     */
    public function testOhneBenutzernamenKeineAnmeldung(): void
    {
        $this->connection->update('tl_member', ['username' => null], ['id' => 5]);

        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('login');

        $this->hook($security, $this->createMock(UserProviderInterface::class), atOnce: true);

        self::assertSame([], $this->warnings);
    }

    /**
     * What stops the login — here Contao's user checker on a disabled account —
     * stops the login only: the registration goes through, the log says why.
     */
    public function testEineAbgelehnteAnmeldungLaesstDieRegistrierungDurchUndWirdProtokolliert(): void
    {
        $users = $this->createMock(UserProviderInterface::class);
        $users->method('loadUserByIdentifier')->willReturn($this->createMock(FrontendUser::class));

        $security = $this->createMock(Security::class);
        $security->method('login')->willThrowException(new DisabledException('Account is disabled.'));

        $this->hook($security, $users, atOnce: true);

        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('Member ID 5', $this->warnings[0]);
        self::assertStringContainsString('Account is disabled.', $this->warnings[0]);
    }

    /**
     * After the account is opened and has its username — both hooks of this
     * bundle at Contao's default priority, this one below them.
     */
    public function testLaeuftNachFreischaltungUndBenutzername(): void
    {
        $priority = static fn (string $class): int => (new \ReflectionMethod($class, '__invoke'))->getAttributes(AsHook::class)[0]->newInstance()->priority ?? 0;

        self::assertLessThan($priority(RegistrationActivation::class), $priority(RegistrationLogin::class));
        self::assertLessThan($priority(RegistrationUsername::class), $priority(RegistrationLogin::class));
    }

    /**
     * @param UserProviderInterface<FrontendUser> $users
     */
    private function hook(Security $security, UserProviderInterface $users, bool $atOnce): void
    {
        $model = $this->createMock(ModuleModel::class);
        $model->method('row')->willReturn(['type' => 'registration', 'consho_activateAtOnce' => $atOnce ? '1' : '']);

        $module = $this->createMock(Module::class);
        $module->method('getModel')->willReturn($model);

        $logger = new class(function (string $line): void { $this->warnings[] = $line; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)((string) $message);
            }
        };

        (new RegistrationLogin($this->connection, $security, $users, $logger))(5, [], $module);
    }
}
