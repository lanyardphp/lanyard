<?php

namespace Lanyard\Connect;

use Closure;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use LogicException;

/**
 * Laravel's password brokers, each wrapped so a reset link or a reset for
 * an email at an SSO domain is refused (SsoDomainsPasswordBroker). A named
 * class rather than an anonymous one, so static analysis of an app that
 * loads the connector can find it. The domains come through the service
 * provider, from the container that made the brokers (under Octane the
 * request's copy).
 *
 * @internal
 */
final class SsoDomainsPasswordBrokerManager extends PasswordBrokerManager
{
    /** @param  Closure(): SsoDomains  $domains */
    public function __construct($app, private readonly Closure $domains)
    {
        parent::__construct($app);
    }

    protected function resolve($name): SsoDomainsPasswordBroker
    {
        $broker = parent::resolve($name);

        return $broker instanceof PasswordBroker
            ? new SsoDomainsPasswordBroker($broker, ($this->domains)())
            : throw new LogicException('Laravel made a password broker the connector cannot wrap, so resets would stay open for SSO domains.');
    }
}
