<?php

namespace Lanyard\Access;

/** An app a person may open from the launcher (Launcher::appsFor()). */
final readonly class LauncherApp
{
    /** @param  string  $url  the app's initiate login URI with this provider as iss */
    public function __construct(public string $clientId, public string $name, public string $url) {}
}
