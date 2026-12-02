<?php

namespace Devdojo\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A social login took over an account whose email was never verified. Apps can
 * listen to revoke their own credentials for it, such as API keys.
 */
class UnverifiedAccountClaimed
{
    use Dispatchable;

    public function __construct(public $user, public string $provider) {}
}
