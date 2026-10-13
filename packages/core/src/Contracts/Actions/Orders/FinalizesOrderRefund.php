<?php

namespace Lunar\Core\Contracts\Actions\Orders;

use Lunar\Core\DataObjects\FinalizeOrderRefundRequest;
use Lunar\Core\DataObjects\FinalizeOrderRefundResult;

interface FinalizesOrderRefund
{
    public function execute(FinalizeOrderRefundRequest $request): FinalizeOrderRefundResult;
}
