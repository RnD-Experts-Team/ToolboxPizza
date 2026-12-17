<?php

namespace App\Enums;

/**
 * Where a dispute is, as the Data service's decisions say. Submitted here;
 * Data moves it on with `data.v1.incentive.dispute.decided`.
 *
 *   submitted ──▶ under_review ──▶ decided
 */
enum IncentiveDisputeStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Decided = 'decided';
}
