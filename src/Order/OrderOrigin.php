<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * Where an order came from, frozen on it as JSON (tl_consho_order.origin).
 *
 * NULL in the column is the checkout or a subscription's follow-up order. An
 * order placed for a customer who phoned carries only the way in; an imported
 * one names the old system and its own id there, and may point to the old
 * invoice and say what the old status was called.
 *
 * One column rather than one per fact: none of this is ever filtered or summed,
 * it is read back to tell an operator what they are looking at and to let an
 * import recognise its own orders. It holds references only — never a name, an
 * address or an e-mail address — so erasing a customer has nothing to do here.
 * It is read in PHP, not with a JSON function in SQL, which MySQL and SQLite
 * answer differently.
 */
final class OrderOrigin
{
    private const MAX_LENGTH = 255;

    private function __construct(
        public readonly OrderOriginVia $via,
        public readonly string $source = '',
        public readonly string $reference = '',
        public readonly string $invoiceNumber = '',
        public readonly string $invoiceFile = '',
        public readonly string $status = '',
        public readonly int $importedAt = 0,
    ) {
    }

    public static function connect(): self
    {
        return new self(OrderOriginVia::Connect);
    }

    /**
     * @param string $source        a short name for the old system, e.g. "xtcommerce"
     * @param string $reference     the order's id in the old system
     * @param string $invoiceNumber the old invoice's number; with it Consho issues none
     * @param string $invoiceFile   the old invoice as a file in the file manager
     * @param string $status        what the old system called the order's status
     * @param int    $importedAt    when the import wrote it — what came later was done in Consho
     *
     * @throws \InvalidArgumentException
     */
    public static function import(string $source, string $reference, string $invoiceNumber = '', string $invoiceFile = '', string $status = '', int $importedAt = 0): self
    {
        $origin = new self(OrderOriginVia::Import, trim($source), trim($reference), trim($invoiceNumber), trim($invoiceFile), trim($status), max(0, $importedAt));

        if ('' === $origin->source || '' === $origin->reference) {
            throw new \InvalidArgumentException('An imported order needs a source and a reference (the order\'s id in the old system).');
        }

        // ".." would lead out of the file manager for whoever opens it later.
        if ('' !== $origin->invoiceFile && (!str_starts_with($origin->invoiceFile, 'files/') || 1 === preg_match('~\\\\|(^|/)\.\.(/|$)~', $origin->invoiceFile))) {
            throw new \InvalidArgumentException('The invoice file is a path in the file manager, starting with "files/".');
        }

        foreach ($origin->values() as $key => $value) {
            if (mb_strlen($value) > self::MAX_LENGTH) {
                throw new \InvalidArgumentException(sprintf('"%s" is longer than %d characters.', $key, self::MAX_LENGTH));
            }
        }

        return $origin;
    }

    /**
     * Null for the checkout, and for anything this class did not write: a
     * hand-edited value is not trusted to say where an order came from.
     */
    public static function fromJson(string|null $json): self|null
    {
        if (null === $json || '' === $json) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($data) || !\is_string($data['via'] ?? null)) {
            return null;
        }

        $via = OrderOriginVia::tryFrom($data['via']);

        if (OrderOriginVia::Connect === $via) {
            return self::connect();
        }

        if (OrderOriginVia::Import !== $via) {
            return null;
        }

        $text = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : '';

        try {
            return self::import($text('source'), $text('reference'), $text('invoiceNumber'), $text('invoiceFile'), $text('status'), \is_int($data['importedAt'] ?? null) ? $data['importedAt'] : 0);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether the previous shop issued the invoice. The file alone counts too:
     * an invoice whose number nobody typed in is still one.
     */
    public function isInvoiced(): bool
    {
        return '' !== $this->invoiceNumber || '' !== $this->invoiceFile;
    }

    /**
     * What to call the previous shop's invoice: its number, else the name of
     * its file, '' where the previous shop issued none.
     */
    public function invoiceReference(): string
    {
        return '' !== $this->invoiceNumber ? $this->invoiceNumber : basename($this->invoiceFile);
    }

    public function toJson(): string
    {
        $data = ['via' => $this->via->value] + array_filter($this->values(), static fn (string $value): bool => '' !== $value);

        if ($this->importedAt > 0) {
            $data['importedAt'] = $this->importedAt;
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{source: string, reference: string, invoiceNumber: string, invoiceFile: string, status: string}
     */
    private function values(): array
    {
        return [
            'source' => $this->source,
            'reference' => $this->reference,
            'invoiceNumber' => $this->invoiceNumber,
            'invoiceFile' => $this->invoiceFile,
            'status' => $this->status,
        ];
    }
}
