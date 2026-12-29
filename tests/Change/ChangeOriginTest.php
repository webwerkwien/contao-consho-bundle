<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Change;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOrigin;

final class ChangeOriginTest extends TestCase
{
    /**
     * @dataProvider requests
     *
     * @param array<string, string>|null $attributes
     */
    public function testTheRequestSaysWhereAChangeComesFrom(array|null $attributes, string $expected): void
    {
        $stack = new RequestStack();

        if (null !== $attributes) {
            $stack->push(new Request(attributes: $attributes));
        }

        self::assertSame($expected, (new ChangeOrigin($stack))->current());
    }

    /**
     * @return iterable<string, array{array<string, string>|null, string}>
     */
    public static function requests(): iterable
    {
        yield 'back end' => [['_scope' => 'backend'], 'backend'];
        yield 'front end' => [['_scope' => 'frontend'], 'shop'];
        yield 'webhook without a scope' => [[], 'shop'];
        yield 'no request' => [null, 'console'];
        yield 'web cron' => [['_scope' => 'frontend', '_route' => 'contao_frontend_cron'], 'console'];
    }

    /** A command puts a request on the stack to run the callbacks of a mask. */
    public function testACommandStaysOneWithABackEndRequestOnTheStack(): void
    {
        $stack = new RequestStack();
        $origin = new ChangeOrigin($stack);
        $origin->commandStarts();
        $stack->push(new Request(attributes: ['_scope' => 'backend']));

        self::assertSame('console', $origin->current());
        self::assertSame('api:4', $origin->during('api:4', $origin->current(...)));
    }

    public function testACommandStartedInsideARequestIsTheRequests(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request(attributes: ['_scope' => 'backend']));
        $origin = new ChangeOrigin($stack);
        $origin->commandStarts();

        self::assertSame('backend', $origin->current());
    }

    public function testANamedOriginAppliesToItsWorkOnly(): void
    {
        $origin = new ChangeOrigin(new RequestStack());

        $seen = $origin->during('api:4', static fn (): array => [
            $origin->current(),
            $origin->during(ChangeOrigin::MODULE, $origin->current(...)),
            $origin->current(),
        ]);

        self::assertSame(['api:4', 'module', 'api:4'], $seen);
        self::assertSame('console', $origin->current());
    }

    public function testANamedOriginEndsWithAnErrorToo(): void
    {
        $origin = new ChangeOrigin(new RequestStack());

        try {
            $origin->during('api:4', static fn () => throw new \RuntimeException('broken'));
        } catch (\RuntimeException) {
        }

        self::assertSame('console', $origin->current());
    }

    /** The column would cut it off, and the key would no longer know its own changes. */
    public function testAnOriginTooLongForTheColumnIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ChangeOrigin(new RequestStack()))->during(str_repeat('x', 33), static fn (): int => 1);
    }
}
