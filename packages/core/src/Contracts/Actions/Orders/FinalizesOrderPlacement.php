<?php

namespace Lunar\Core\Contracts\Actions\Orders;

use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementResult;

interface FinalizesOrderPlacement
{
    public function execute(
        FinalizeOrderPlacementRequest $request,
    ): FinalizeOrderPlacementResult;
}
