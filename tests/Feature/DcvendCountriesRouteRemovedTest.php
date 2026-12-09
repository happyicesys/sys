<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The unauthenticated `GET /api/vends/operators/{code}/update-dcvends-countries` let anyone make
 * mark1 publish TYPEUPDATECOUNTRYCODE to every machine of an operator, and old big-board builds
 * (167-301) answer that frame with a call to dcvend.com whether or not DCVend is enabled on them.
 * dcvend.com is being shut down (DCVEND_SHUTDOWN_AUDIT_2026-12-09.md), so the route is gone.
 */
class DcvendCountriesRouteRemovedTest extends TestCase
{
    public function test_update_dcvends_countries_route_no_longer_exists(): void
    {
        $this->get('/api/vends/operators/HIPL/update-dcvends-countries')->assertNotFound();
    }
}
