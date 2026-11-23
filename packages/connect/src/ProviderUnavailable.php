<?php

namespace Lanyard\Connect;

use RuntimeException;

/**
 * The provider can't be used for signing in: its discovery document names
 * another issuer or lacks an endpoint, or it can't be reached at all
 * (ProviderUnreachable). A browser gets a page that says so (502: the
 * upstream failed) instead of an error page: ConnectServiceProvider renders it.
 */
class ProviderUnavailable extends RuntimeException {}
