<?php declare(strict_types=1);

namespace Illuminate\Database\Eloquent;

use Override as Intentional;

/** @method static Builder whereIn(string $field, array $values) */
class Builder
{
    public static function nativeStatic(): void {}
}

(new Builder())->whereIn('id', [1]);
(new Builder())->nativeStatic(); // @phpstan-ignore static.invocationViaThis

class Model
{
    protected array $casts = [];
    protected array $state = [];
}

class ReadOnlyModel extends Model
{
    #[Intentional]
    protected array $casts = ['id' => 'int'];
    protected array $state = []; // @phpstan-ignore class.overridesField

    public function save(array $options = []): never
    {
        throw new \LogicException('Read-only');
    }

    public function write(int $value): void // @phpstan-ignore parameter.unused
    {
        echo 'Writing';
    }
}
