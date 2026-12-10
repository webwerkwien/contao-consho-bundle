<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\CoreBundle\Security\Authentication\AuthenticationSuccessHandler;
use Contao\FrontendUser;
use Contao\Module;
use Contao\ModuleModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Scheb\TwoFactorBundle\Security\TwoFactor\Trusted\TrustedDeviceManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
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

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        $this->connection->insert('tl_member', ['id' => 5, 'username' => 'kunde@example.org', 'email' => 'kunde@example.org', 'login' => 1]);

        $this->requestStack = new RequestStack();
        $this->requestStack->push(Request::create('https://shop.example.com/registrieren', 'POST', ['FORM_SUBMIT' => 'tl_registration_13']));
    }

    /**
     * Contao's own success handler, not a mock: it reads its redirect target
     * from `_target_path` and threw without it — after the token was set, but
     * before LoginSuccessEvent (new session ID, basket takeover). The
     * registration form has no such field; the hook lends it one.
     */
    public function testContaosErfolgsHandlerLaeuftDurch(): void
    {
        $user = $this->createMock(FrontendUser::class);
        $user->expects(self::once())->method('save');

        $users = $this->createMock(UserProviderInterface::class);
        $users->method('loadUserByIdentifier')->willReturn($user);

        $responses = [];
        $security = $this->createMock(Security::class);
        $security->method('login')->willReturnCallback(function (FrontendUser $user) use (&$responses): null {
            $request = $this->requestStack->getCurrentRequest();
            self::assertNotNull($request);
            $responses[] = $this->contaoSuccessHandler()->onAuthenticationSuccess($request, new UsernamePasswordToken($user, RegistrationLogin::FIREWALL));

            return null;
        });

        $this->hook($security, $users, atOnce: true);

        self::assertSame([], $this->warnings);
        self::assertCount(1, $responses);
        self::assertSame('https://shop.example.com/registrieren', $responses[0]->getTargetUrl());
    }

    /**
     * The borrowed field is gone afterwards — also when the login fails —
     * so nothing later in the request mistakes it for a submitted one.
     */
    public function testDasGelieheneFeldIstDanachWiederWeg(): void
    {
        $users = $this->createMock(UserProviderInterface::class);
        $users->method('loadUserByIdentifier')->willReturn($this->createMock(FrontendUser::class));

        $security = $this->createMock(Security::class);
        $security->method('login')->willThrowException(new \RuntimeException('Listener failed.'));

        $this->hook($security, $users, atOnce: true);

        self::assertFalse($this->requestStack->getCurrentRequest()?->request->has('_target_path'));
    }

    /**
     * A form that sends its own target keeps it, before and after.
     */
    public function testEinMitgeschicktesZielBleibtUnberuehrt(): void
    {
        $own = base64_encode('https://shop.example.com/kasse');
        $this->requestStack->getCurrentRequest()?->request->set('_target_path', $own);

        $seen = [];
        $users = $this->createMock(UserProviderInterface::class);
        $users->method('loadUserByIdentifier')->willReturn($this->createMock(FrontendUser::class));

        $security = $this->createMock(Security::class);
        $security->method('login')->willReturnCallback(function () use (&$seen): null {
            $seen[] = $this->requestStack->getCurrentRequest()?->request->get('_target_path');

            return null;
        });

        $this->hook($security, $users, atOnce: true);

        self::assertSame([$own], $seen);
        self::assertSame($own, $this->requestStack->getCurrentRequest()?->request->get('_target_path'));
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
     * After the account is opened and has its username: the username first,
     * at Contao's default priority, then the activation with its confirmation
     * mail, which names the username, then this one.
     */
    public function testLaeuftNachFreischaltungUndBenutzername(): void
    {
        $priority = static fn (string $class): int => (new \ReflectionMethod($class, '__invoke'))->getAttributes(AsHook::class)[0]->newInstance()->priority ?? 0;

        self::assertLessThan($priority(RegistrationActivation::class), $priority(RegistrationLogin::class));
        self::assertLessThan($priority(RegistrationUsername::class), $priority(RegistrationLogin::class));
        self::assertLessThan($priority(RegistrationUsername::class), $priority(RegistrationActivation::class), 'the confirmation names the username');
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

        (new RegistrationLogin($this->connection, $security, $users, $this->requestStack, $logger))(5, [], $module);
    }

    private function contaoSuccessHandler(): AuthenticationSuccessHandler
    {
        // No member group with a redirect page: the handler falls back to `_target_path`.
        $pages = $this->createMock(Adapter::class);
        $pages->method('__call')->willReturn(null);

        $framework = $this->createMock(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($pages);

        return new AuthenticationSuccessHandler(
            $framework,
            $this->createMock(TrustedDeviceManagerInterface::class),
            $this->createMock(FirewallMap::class),
            $this->createMock(ContentUrlGenerator::class),
            new UriSigner('secret'),
            $this->createMock(TokenStorageInterface::class),
        );
    }
}
