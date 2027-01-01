<?php

namespace App\Models;

use App\Support\HerdEnvironment;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Installation extends Model
{
    use HasFactory;

    /** @var array<int, string> */
    protected $fillable = [
        'section_id',
        'name',
        'path',
        'hidden',
        'status',
        'progress',
        'current_step',
        'output',
        'last_updated_at',
    ];

    /** @var array<int, string> */
    protected $appends = ['display_path'];

    /**
     * The custom section this installation belongs to, or null for a Laravel site.
     *
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * Limit the query to one section, where null is the Laravel sites.
     *
     * @param  Builder<Installation>  $query
     */
    #[Scope]
    protected function inSection(Builder $query, ?int $sectionId): void
    {
        $query->where('section_id', $sectionId);
    }

    /**
     * The path with the home directory shortened to a tilde.
     *
     * @return Attribute<string, never>
     */
    protected function displayPath(): Attribute
    {
        return Attribute::get(fn (): string => HerdEnvironment::shortenHome($this->path));
    }

    /**
     * Whether this installation is the update manager itself.
     */
    public function isSelf(): bool
    {
        return realpath($this->path) === realpath(base_path());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hidden' => 'boolean',
            'last_updated_at' => 'datetime',
        ];
    }
}
