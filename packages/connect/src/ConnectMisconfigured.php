<?php

namespace Lanyard\Connect;

use LogicException;

/** Lanyard Connect's configuration asks for something it can't do. The message says what to change. */
class ConnectMisconfigured extends LogicException
{
    public static function unknownProvider(string $name): self
    {
        return new self("Lanyard Connect has no provider named [{$name}]. Add it under 'providers' in config/lanyard-connect.php, or name one that is there.");
    }

    public static function incompleteProvider(string $name): self
    {
        return new self("The Lanyard Connect provider [{$name}] needs an issuer, a client_id and a client_secret. Set them under 'providers.{$name}' in config/lanyard-connect.php (the default provider reads OIDC_ISSUER, OIDC_CLIENT_ID and OIDC_CLIENT_SECRET).");
    }

    public static function insecureIssuer(string $name): self
    {
        return new self("The Lanyard Connect provider [{$name}] has an issuer that isn't https. Outside the local and testing environments codes and tokens only go over https: set 'providers.{$name}.issuer' in config/lanyard-connect.php (OIDC_ISSUER for the default provider) to the provider's https URL.");
    }

    public static function unknownProfile(string $name, mixed $profile): self
    {
        $given = is_string($profile) ? $profile : get_debug_type($profile);

        return new self("The Lanyard Connect provider [{$name}] has the profile [{$given}]. Set 'providers.{$name}.profile' in config/lanyard-connect.php to standard (any OpenID provider) or lanyard (a Lanyard IdP).");
    }

    public static function directoryNeedsLanyard(string $name): self
    {
        return new self("The directory is a Lanyard API, and the provider [{$name}] uses the standard profile. If it is a Lanyard IdP, set 'providers.{$name}.profile' to lanyard in config/lanyard-connect.php.");
    }

    public static function noAgentResource(): self
    {
        return new self("AuthenticateAgent lets in only tokens bound to this MCP server's resource, and none is set. Set 'agents.resource' in config/lanyard-connect.php (OIDC_MCP_RESOURCE) to the https URL registered for it at the provider (Lanyard: php artisan lanyard:client-settings <client> --resource=https://…).");
    }

    public static function subjectColumnWithSeveralProviders(): self
    {
        return new self("'users.subject_column' keeps shadow users by sub alone, which only an app with one provider may do: two providers can give two people the same sub. Set it to null in config/lanyard-connect.php to keep them by (issuer, sub) in the sso_identities table.");
    }

    public static function noUserModel(): self
    {
        return new self("Lanyard Connect can't tell which model your users are. Set 'users.model' in config/lanyard-connect.php, or give the web guard an Eloquent user provider.");
    }

    public static function cannotPruneCookieSessions(): self
    {
        return new self("The cookie session driver keeps sessions in the browser, so lanyard-connect:prune can't tell which have ended. If your sessions live in another store, name it in 'session_store' in config/lanyard-connect.php; otherwise don't schedule the command.");
    }

    public static function unknownCredentialChangeRule(mixed $rule): self
    {
        $given = is_string($rule) ? $rule : get_debug_type($rule);

        return new self("'signals.credential_change' is [{$given}]. Set it in config/lanyard-connect.php to revoked (sign out when a credential is revoked or deleted, or a password changes), sign_out (on every change) or ignore.");
    }
}
