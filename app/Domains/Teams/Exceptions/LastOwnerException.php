<?php

declare(strict_types=1);

namespace App\Domains\Teams\Exceptions;

use DomainException;
use Illuminate\Http\RedirectResponse;

final class LastOwnerException extends DomainException
{
    public const MESSAGE = 'A team needs at least one owner. Make someone else an owner first.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): RedirectResponse
    {
        return back()->withErrors(['member' => self::MESSAGE]);
    }
}
