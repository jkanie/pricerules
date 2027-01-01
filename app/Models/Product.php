<?php

namespace App\Models;

use App\Models\Concerns\MatchesTextAtoZ;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use MatchesTextAtoZ;

    protected $fillable = ['sku', 'name', 'price_cents', 'cost_cents', 'category'];

    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'cost_cents' => 'integer'];
    }

    /**
     * The products whose SKU or name holds the text, ignoring the case of A to Z, as ?q= of GET /api/products and
     * --search of products:list keep them. % and _ in the text are plain characters.
     */
    public function scopeMatching(Builder $query, string $text): void
    {
        self::whereHoldsText($query, ['sku', 'name'], $text);
    }

    /**
     * The order of GET /api/products and products:list, the same on SQLite and PostgreSQL: SKUs and names in code
     * point order, names with A to Z folded, as ?q= matches them. Any other column, such as the price, has its SKU
     * order for ties.
     */
    public function scopeSortedBy(Builder $query, string $column, string $direction = 'asc'): void
    {
        if ($column === 'sku' || $column === 'name') {
            self::orderByText($query, $column, $direction, $column === 'name');
        } else {
            $query->orderBy($column, $direction);
        }
        if ($column !== 'sku') {
            self::orderByText($query, 'sku', 'asc');
        }
    }

    /** @return array{sku: string, name: string, price_cents: int, cost_cents: ?int, category: ?string} */
    public function forEngine(): array
    {
        return [
            'sku' => $this->sku,
            'name' => $this->name,
            'price_cents' => $this->price_cents,
            'cost_cents' => $this->cost_cents,
            'category' => $this->category,
        ];
    }
}
