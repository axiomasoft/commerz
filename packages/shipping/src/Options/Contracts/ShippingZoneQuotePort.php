<?php

declare(strict_types=1);

namespace Commerz\Shipping\Options\Contracts;

use Commerz\Ports\Delivery\Data\DeliveryRequest;
use Packman\Attributes\Api;

/** Neutral read-only port for calculating delivery options from shipping zones and rates. */
#[Api(since: '0.1')]
interface ShippingZoneQuotePort extends ShippingOptions
{
    /** Returns the available zone-priced options for the request. */
    /** @return list<\Commerz\Ports\Delivery\Data\DeliveryOption> */
    public function quote(DeliveryRequest $request): array;
}
