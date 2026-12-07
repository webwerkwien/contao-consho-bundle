<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\FrontendTemplate;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationActivation;
use Webwerkwien\ContaoConshoBundle\Customer\ShopLoginLabel;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * KK-3: the login module says "E-mail address" on the pages of a shop, and
 * stays as Contao has it everywhere else.
 */
final class ShopLoginLabelTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_page');

        $this->connection->insert('tl_page', ['id' => 1, 'type' => 'root', 'title' => 'Shop', 'consho_shop' => 1]);
        $this->connection->insert('tl_page', ['id' => 2, 'type' => 'root', 'title' => 'Blog']);
    }

    public function testAnmeldemodulImShopHeisstEmailAdresse(): void
    {
        self::assertSame('E-Mail-Adresse', $this->label(1)->labelFor('mod_login'));
    }

    public function testVarianteDesAnmeldemodulsAuch(): void
    {
        self::assertSame('E-Mail-Adresse', $this->label(1)->labelFor('mod_login_shop'));
    }

    public function testOhneShopAmStartpunktBleibtContao(): void
    {
        self::assertNull($this->label(2)->labelFor('mod_login'));
    }

    public function testAnderesTemplateBleibt(): void
    {
        self::assertNull($this->label(1)->labelFor('mod_registration'));
        self::assertNull($this->label(1)->labelFor('be_login'));
        self::assertNull($this->label(1)->labelFor('mod_logindata'));
    }

    public function testOhneSeiteBleibtContao(): void
    {
        self::assertNull($this->label(null)->labelFor('mod_login'));
    }

    public function testHookSetztDieBeschriftungAmTemplate(): void
    {
        $template = $this->template('mod_login');
        $template->setData(['username' => 'Benutzername', 'password' => 'Passwort']);

        $this->label(1)($template);

        self::assertSame(['username' => 'E-Mail-Adresse', 'password' => 'Passwort'], $template->getData());
    }

    public function testHookLaesstFremdeTemplatesInRuhe(): void
    {
        $template = $this->template('mod_login');
        $template->setData(['username' => 'Benutzername']);

        $this->label(2)($template);

        self::assertSame(['username' => 'Benutzername'], $template->getData());
    }

    private function template(string $name): FrontendTemplate
    {
        $template = $this->getMockBuilder(FrontendTemplate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getName'])
            ->getMock();
        $template->method('getName')->willReturn($name);

        return $template;
    }

    private function label(int|null $rootOfPage): ShopLoginLabel
    {
        $requests = new RequestStack();

        if (null !== $rootOfPage) {
            $page = $this->createMock(PageModel::class);
            $page->method('__get')->willReturnMap([['type', 'regular'], ['rootId', $rootOfPage], ['id', 9]]);

            $request = new Request();
            $request->attributes->set('pageModel', $page);
            $requests->push($request);
        }

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], string|null $domain = null): string => 'CONSHO.login.username' === $id && 'contao_default' === $domain ? 'E-Mail-Adresse' : $id,
        );

        return new ShopLoginLabel($this->connection, new RegistrationActivation($this->connection, $requests), $translator);
    }
}
