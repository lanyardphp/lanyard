<?php

namespace Lanyard\Access;

/** Who may use a client: everyone, or only the groups and people assigned to it. */
enum ClientAccess: string
{
    case Everyone = 'everyone';
    case Assigned = 'assigned';
}
