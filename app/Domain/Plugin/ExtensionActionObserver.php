<?php

namespace App\Domain\Plugin;

use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Supplier;
use App\Domain\Customer\Models\CustomerAddress;
use Illuminate\Database\Eloquent\Model;

/**
 * Fires the published save actions for models that are written from many places
 * (admin, REST, GraphQL, imports, extensions): action.{name}.before on saving and .after on saved.
 * Listeners get the id and a few reference fields, never the model.
 */
class ExtensionActionObserver
{
    /** @var array<class-string, array{0: string, 1: list<string>}> */
    protected const ACTIONS = [
        Category::class => ['catalog.category.save', ['parent_id', 'is_enabled']],
        Brand::class => ['catalog.brand.save', ['is_enabled']],
        Supplier::class => ['catalog.supplier.save', ['is_enabled']],
        CustomerAddress::class => ['customer.address.save', ['customer_id', 'country_code']],
    ];

    public function saving(Model $model): void
    {
        $this->fire($model, 'before');
    }

    public function saved(Model $model): void
    {
        $this->fire($model, 'after');
    }

    protected function fire(Model $model, string $when): void
    {
        [$name, $fields] = self::ACTIONS[$model::class] ?? [null, []];
        if ($name === null) {
            return;
        }
        $payload = ['id' => $model->getKey() !== null ? (int) $model->getKey() : null, 'is_new' => ! $model->exists || $model->wasRecentlyCreated];
        foreach ($fields as $field) {
            $value = $model->getAttribute($field);
            if (is_scalar($value) || $value === null) {
                $payload[$field] = $value;
            }
        }
        wento_action($name, $when, $payload);
    }
}
