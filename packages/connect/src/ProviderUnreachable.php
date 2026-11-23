<?php

namespace Lanyard\Connect;

/**
 * The provider can't be reached, or answers with an error: an outage, not
 * a misconfiguration. A browser gets the same page; a caller that can do
 * without the provider for now (a silent sign in, signing out here) carries
 * on without it.
 */
class ProviderUnreachable extends ProviderUnavailable {}
