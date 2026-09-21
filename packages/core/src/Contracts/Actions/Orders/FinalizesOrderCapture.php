<?php

namespace Lunar\Core\Contracts\Actions\Orders;

use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderCaptureResult;

interface FinalizesOrderCapture
{
    public function execute(
        FinalizeOrderCaptureRequest $request,
    ): FinalizeOrderCaptureResult;
}
