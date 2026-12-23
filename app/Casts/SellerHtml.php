<?php

namespace App\Casts;

use App\Domain\Security\HtmlSanitizer;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Security: seller-authored rich text (shop description, policies, vacation message, brand
 * description) is rendered as HTML on public storefront pages. Sanitize on every write, whatever
 * the save path (seller portal, application form, admin, import), with the strict basic allowlist.
 * Reads pass through; public presenters sanitize again for rows saved before this cast existed.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class SellerHtml implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : (string) $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value === '' ? '' : null;
        }

        return HtmlSanitizer::cleanBasic((string) $value);
    }
}
