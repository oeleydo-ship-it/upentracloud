<?php

declare(strict_types=1);

namespace App\Domains\SourceControl\Contracts;

interface SourceControlProvider
{
    /**
     * Repositories accessible to the authenticated user.
     *
     * @return list<array{fullName: string, private: bool, defaultBranch: string}>
     */
    public function repositories(): array;

    /**
     * Branch names for the given repository.
     *
     * @return list<string>
     */
    public function branches(string $fullName): array;
}
