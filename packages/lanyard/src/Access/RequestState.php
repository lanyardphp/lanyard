<?php

namespace Lanyard\Access;

/** Where an access request stands: waiting for a decision, or decided. */
enum RequestState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Denied = 'denied';
}
