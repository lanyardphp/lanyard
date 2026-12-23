<?php

namespace Lanyard\OAuth\Entities;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;

/** @internal */
final class ScopeEntity implements ScopeEntityInterface
{
    use EntityTrait, ScopeTrait;

    /** @param  non-empty-string  $name */
    public function __construct(string $name)
    {
        $this->setIdentifier($name);
    }
}
