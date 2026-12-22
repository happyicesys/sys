<?php

namespace Tests\Feature;

use App\Exceptions\CityboxApiException;
use App\Services\Citybox\OpenapiClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenapiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'citybox.openapi.enabled' => true,
            'citybox.openapi.base_url' => 'https://openapi.citybox.test',
            'citybox.openapi.app_id' => 'APP123',
            'citybox.openapi.secret' => 'test-secret',
            'citybox.openapi.timeout' => 5,
        ]);
    }

    private function fakeToken(): void
    {
        Http::fake([
            'openapi.citybox.test/api/Openapi/get_access_token' => Http::response([
                'code' => 200,
                'body' => ['access_token' => 'TOK1', 'express_in' => 3600],
            ]),
        ]);
    }

    public function test_box_list_fetches_token_then_calls_signed_and_returns_body(): void
    {
        $this->fakeToken();
        Http::fake([
            'openapi.citybox.test/api/Openapi/box_list' => Http::response([
                'code' => 200,
                'body' => [[
                    'equipment_id' => 'ICB23EHWFC5B',
                    'name' => '测试点位',
                    'status' => 1,
                    'type' => 'visual-2',
                    'equipment_online_status' => 1,
                ]],
            ]),
        ]);

        $body = app(OpenapiClient::class)->boxList(['equipment_status' => 1]);

        $this->assertSame('ICB23EHWFC5B', $body[0]['equipment_id']);

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'box_list')) {
                return false;
            }

            // Every business call must carry the token + tenant + a signature.
            return $request['access_token'] === 'TOK1'
                && $request['app_id'] === 'APP123'
                && isset($request['timestamp'], $request['sign']);
        });
    }

    public function test_access_token_is_cached_across_calls(): void
    {
        $this->fakeToken();
        Http::fake([
            'openapi.citybox.test/api/Openapi/device_product' => Http::response(['code' => 200, 'body' => ['goods' => []]]),
            'openapi.citybox.test/api/Openapi/box_list' => Http::response(['code' => 200, 'body' => []]),
        ]);

        $client = app(OpenapiClient::class);
        $client->boxList();
        $client->deviceProduct('ICB23EHWFC5B');

        Http::assertSentCount(3); // one token fetch + two business calls, not two token fetches
    }

    public function test_token_cache_honors_reported_express_in_not_a_guessed_ttl(): void
    {
        // Regression: Cache::remember() fixes TTL before the fetch, so a short
        // express_in (here 200s → cached 80s after the 120s buffer) would have
        // been cached for the default ~1h and served dead for ~50 min.
        Http::fake([
            'openapi.citybox.test/api/Openapi/get_access_token' => Http::sequence()
                ->push(['code' => 200, 'body' => ['access_token' => 'TOK1', 'express_in' => 200]])
                ->push(['code' => 200, 'body' => ['access_token' => 'TOK2', 'express_in' => 3600]]),
            'openapi.citybox.test/api/Openapi/box_list' => Http::response(['code' => 200, 'body' => []]),
        ]);

        $client = app(OpenapiClient::class);
        $client->boxList();                    // fetches TOK1, cached 80s
        $this->assertSame('TOK1', $client->accessToken());

        $this->travel(90)->seconds();          // past the 80s TTL
        $client->boxList();                    // must re-fetch → TOK2

        $this->assertSame('TOK2', $client->accessToken());
    }

    public function test_transient_connection_error_is_retried_and_recovers(): void
    {
        $this->fakeToken();
        // First attempt: connection error; second: fine. Retry must absorb it.
        Http::fake([
            'openapi.citybox.test/api/Openapi/box_list' => Http::sequence()
                ->pushFailedConnection()
                ->push(['code' => 200, 'body' => [['equipment_id' => 'E1']]]),
        ]);

        $body = app(OpenapiClient::class)->boxList();

        $this->assertSame('E1', $body[0]['equipment_id']);
    }

    public function test_persistent_connection_error_surfaces_as_citybox_exception_not_raw_guzzle(): void
    {
        $this->fakeToken();
        config(['citybox.openapi.retries' => 2]);
        Http::fake([
            'openapi.citybox.test/api/Openapi/box_list' => Http::sequence()
                ->pushFailedConnection()->pushFailedConnection()->pushFailedConnection(),
        ]);

        try {
            app(OpenapiClient::class)->boxList();
            $this->fail('expected CityboxApiException');
        } catch (CityboxApiException $e) {
            $this->assertStringContainsString('unreachable after retries', $e->getMessage());
            $this->assertInstanceOf(\Illuminate\Http\Client\ConnectionException::class, $e->getPrevious());
        }
    }

    /** @param  list<string>  $tokens */
    private function fakeTokens(array $tokens): void
    {
        $sequence = Http::sequence();
        foreach ($tokens as $token) {
            $sequence->push(['code' => 200, 'body' => ['access_token' => $token, 'express_in' => 7200]]);
        }
        Http::fake(['openapi.citybox.test/api/Openapi/get_access_token' => $sequence]);
    }

    /** CityBox accepts only $good; anything else gets their real refusal. */
    private function fakeAcceptingOnly(string $path, ?string $good, ?callable $onRefuse = null): void
    {
        Http::fake(["openapi.citybox.test/api/Openapi/{$path}" => function ($request) use ($good, $onRefuse) {
            if ($request['access_token'] === $good) {
                return Http::response(['code' => 200, 'body' => [['equipment_id' => 'E1']]]);
            }
            $onRefuse && $onRefuse();

            return Http::response(['code' => 400, 'body' => ['success' => false, 'message' => 'access_token不正确']]);
        }]);
    }

    private function sentCount(string $path): int
    {
        return Http::recorded(fn ($request) => str_ends_with($request->url(), $path))->count();
    }

    public function test_a_refused_token_is_replaced_and_the_call_sent_again(): void
    {
        Cache::put('citybox:openapi:access_token', 'DEAD', 3600);
        $this->fakeTokens(['NEW']);
        $this->fakeAcceptingOnly('box_list', 'NEW');

        $client = app(OpenapiClient::class);

        $this->assertSame('E1', $client->boxList()[0]['equipment_id']);
        $this->assertSame('NEW', $client->accessToken());
        $this->assertSame(2, $this->sentCount('box_list'));
        $this->assertSame(1, $this->sentCount('get_access_token'));
    }

    public function test_a_refused_token_already_replaced_by_another_job_is_not_fetched_again(): void
    {
        Cache::put('citybox:openapi:access_token', 'DEAD', 3600);
        $this->fakeTokens(['UNWANTED']);
        // While our call is refused, another job caches the good token.
        $this->fakeAcceptingOnly('box_list', 'THEIRS', fn () => Cache::put('citybox:openapi:access_token', 'THEIRS', 3600));

        $this->assertSame('E1', app(OpenapiClient::class)->boxList()[0]['equipment_id']);
        $this->assertSame(0, $this->sentCount('get_access_token'));
    }

    public function test_a_token_refused_twice_throws_after_one_retry(): void
    {
        $this->fakeTokens(['T1', 'T2', 'T3']);
        $this->fakeAcceptingOnly('box_list', null);

        try {
            app(OpenapiClient::class)->boxList();
            $this->fail('expected CityboxApiException');
        } catch (CityboxApiException $e) {
            $this->assertStringContainsString('access_token不正确', $e->getMessage());
        }
        $this->assertSame(2, $this->sentCount('box_list'));
        $this->assertSame(2, $this->sentCount('get_access_token'));
    }

    public function test_the_token_is_fetched_under_a_lock(): void
    {
        $free = null;
        Http::fake(['openapi.citybox.test/api/Openapi/get_access_token' => function () use (&$free) {
            $free = Cache::lock('citybox:openapi:access_token:lock', 5)->get();

            return Http::response(['code' => 200, 'body' => ['access_token' => 'TOK1', 'express_in' => 3600]]);
        }]);

        app(OpenapiClient::class)->accessToken();

        $this->assertFalse($free, 'a second job must not be able to fetch at the same time');
        $this->assertTrue(Cache::lock('citybox:openapi:access_token:lock', 5)->get(), 'released afterwards');
    }

    public function test_another_error_is_not_sent_again(): void
    {
        $this->fakeToken();
        Http::fake(['openapi.citybox.test/api/Openapi/box_list' => Http::response(['code' => 400, 'body' => ['message' => '无权限']])]);

        try {
            app(OpenapiClient::class)->boxList();
            $this->fail('expected CityboxApiException');
        } catch (CityboxApiException) {
        }
        $this->assertSame(1, $this->sentCount('box_list'));
    }

    public function test_non_200_envelope_throws_with_their_message(): void
    {
        $this->fakeToken();
        Http::fake([
            'openapi.citybox.test/api/Openapi/box_list' => Http::response([
                'code' => 400,
                'body' => ['success' => false, 'message' => '无权限'],
            ]),
        ]);

        $this->expectException(CityboxApiException::class);
        $this->expectExceptionMessage('无权限');

        app(OpenapiClient::class)->boxList();
    }

    public function test_disabled_or_unconfigured_throws_before_any_http(): void
    {
        Http::fake();

        config(['citybox.openapi.enabled' => false]);
        try {
            app(OpenapiClient::class)->boxList();
            $this->fail('expected disabled exception');
        } catch (CityboxApiException) {
        }

        config(['citybox.openapi.enabled' => true, 'citybox.openapi.app_id' => null]);
        try {
            app(OpenapiClient::class)->boxList();
            $this->fail('expected unconfigured exception');
        } catch (CityboxApiException) {
        }

        Http::assertNothingSent();
    }
}
