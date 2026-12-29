<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Change;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Where a change comes from: `shop`, `backend`, `console`, or what during()
 * names — `module` for a payment module, `api:<id>` for an API key, which can
 * then leave out its own changes.
 */
class ChangeOrigin
{
    public const SHOP = 'shop';
    public const BACKEND = 'backend';
    public const CONSOLE = 'console';
    public const MODULE = 'module';

    /** The length of tl_consho_change.origin. */
    private const LENGTH = 32;

    private string|null $named = null;

    private bool $command = false;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    /**
     * A command may put a back end request on the stack to run the callbacks
     * of a mask. It stays a command. One started inside a real request does not
     * become one: the request is where the change comes from.
     */
    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function commandStarts(): void
    {
        $this->command = $this->command || null === $this->requestStack->getMainRequest();
    }

    public function current(): string
    {
        if (null !== $this->named) {
            return $this->named;
        }

        if ($this->command) {
            return self::CONSOLE;
        }

        $request = $this->requestStack->getMainRequest();

        // Contao's web cron is a request of its own, but nobody's visit.
        if (null === $request || 'contao_frontend_cron' === $request->attributes->get('_route')) {
            return self::CONSOLE;
        }

        return 'backend' === $request->attributes->get('_scope') ? self::BACKEND : self::SHOP;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function during(string $origin, callable $work): mixed
    {
        if ('' === $origin || \strlen($origin) > self::LENGTH) {
            throw new \InvalidArgumentException(\sprintf('An origin has 1 to %d characters, got "%s".', self::LENGTH, $origin));
        }

        $previous = $this->named;
        $this->named = $origin;

        try {
            return $work();
        } finally {
            $this->named = $previous;
        }
    }
}
