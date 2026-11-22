<?php

declare(strict_types=1);

namespace App\Domains\Provisioning;

use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;

final class ProvisioningServiceProvider extends DomainServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        View::addNamespace('scripts', resource_path('scripts'));
        View::addExtension('sh.blade.php', 'blade');

        // @sh($value): the only way to put a value into a script.
        Blade::directive('sh', fn (string $expression) => "<?php echo escapeshellarg((string) ({$expression})); ?>");

        // PHP swallows the newline right after a closing tag. When @sh(...) ends a line,
        // double the newline (as Blade does for echoes) so the next line isn't joined onto it.
        Blade::precompiler(fn (string $value) => preg_replace(
            '/(@sh\((?:[^()]++|\((?:[^()]++|(?-1))*+\))*+\))(\r?\n)/',
            '$1$2$2',
            $value,
        ) ?? $value);
    }
}
