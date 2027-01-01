<?php

namespace App\Models;

use Database\Factories\SectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user-named tab with hand-picked project folders, such as WordPress plugins.
 */
class Section extends Model
{
    /** @use HasFactory<SectionFactory> */
    use HasFactory;

    /** @var array<int, string> */
    protected $fillable = ['name'];

    /**
     * @return HasMany<Installation, $this>
     */
    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class);
    }

    /**
     * Make the section contain exactly the given project folders.
     *
     * @param  array<int, string>  $paths
     */
    public function syncProjects(array $paths): void
    {
        $this->installations()->whereNotIn('path', $paths)->delete();

        foreach ($paths as $path) {
            $this->installations()->firstOrCreate(['path' => $path], ['name' => basename($path)]);
        }
    }
}
