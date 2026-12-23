<?php

namespace App\Domain\Plugin\Support;

class ModuleRequest
{
    /** Set by capture(): read the customer, cart and locale from the live request when first asked. */
    protected bool $fromLiveRequest = false;

    /** @var array{customer: ?int, cart: ?int, locale: string}|null */
    protected ?array $visitor = null;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public readonly string $method,
        protected array $input,
        protected ?int $customerId = null,
        protected ?int $cartId = null,
        protected string $locale = '',
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function capture(string $method, array $input): self
    {
        $request = new self(strtoupper($method), self::scalarTree($input, 0));
        $request->fromLiveRequest = true;

        return $request;
    }

    /** Signed-in storefront customer making this request, or null for a guest or an admin page. */
    public function customerId(): ?int
    {
        return $this->visitor()['customer'];
    }

    /** The visitor's current cart, or null when they have none. */
    public function cartId(): ?int
    {
        return $this->visitor()['cart'];
    }

    public function locale(): string
    {
        return $this->visitor()['locale'];
    }

    /** @return array{customer: ?int, cart: ?int, locale: string} */
    protected function visitor(): array
    {
        if ($this->visitor === null) {
            if ($this->fromLiveRequest) {
                $shop = new ModuleShop;
                $this->visitor = ['customer' => $shop->customerId(), 'cart' => $shop->cartId(), 'locale' => $shop->locale()];
            } else {
                $this->visitor = ['customer' => $this->customerId, 'cart' => $this->cartId, 'locale' => $this->locale];
            }
        }

        return $this->visitor;
    }

    public function integer(string $key, int $default = 0): int
    {
        $value = $this->input[$key] ?? $default;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->input[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function boolean(string $key, bool $default = false): bool
    {
        $value = $this->input[$key] ?? $default;

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->input;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST' || $this->method === 'PUT' || $this->method === 'PATCH';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected static function scalarTree(array $input, int $depth): array
    {
        if ($depth > 3) {
            return [];
        }
        $out = [];
        foreach ($input as $key => $value) {
            if (is_int($key)) {
                $name = (string) $key;
            } elseif (! is_string($key) || $key === '' || $key[0] === '_' || strlen($key) > 80) {
                continue;
            } else {
                $name = $key;
            }
            if (is_scalar($value) || $value === null) {
                $out[$name] = $value;
            } elseif (is_array($value)) {
                $out[$name] = self::scalarTree($value, $depth + 1);
            }
        }

        return $out;
    }
}
