<?php

namespace Lanyard\SecurityEvents;

/**
 * Where a delivery in the outbox is. A back-channel one is deleted once its
 * client has its logout token; an SSF one (SsfDeliveries) is kept as
 * delivered or cancelled until its event is pruned.
 */
enum LogoutDeliveryState: string
{
    /** Owed: its client hasn't confirmed it yet. */
    case Pending = 'pending';

    /** Given up: the client refused it, or every attempt failed. */
    case Failed = 'failed';

    /** SSF: the receiver took it (a push answered 200 or 202, or a poll acknowledged it). */
    case Delivered = 'delivered';

    /** SSF: not sent, as its stream or client went, or it grew older than receivers accept. */
    case Cancelled = 'cancelled';
}
