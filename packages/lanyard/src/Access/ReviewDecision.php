<?php

namespace Lanyard\Access;

/** What a reviewer decides about one person in an access review (AccessReviews::decide()). */
enum ReviewDecision: string
{
    case Keep = 'keep';
    case Remove = 'remove';
}
