<?php

namespace SocialiteAlpaca\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SocialiteAlpaca\AlpacaProvider;
use SocialiteAlpaca\AlpacaTokenException;
use SocialiteAlpaca\AlpacaUser;

class AlpacaProviderTest extends TestCase
{
    /**
     * @var array<int, array{request: RequestInterface, response: ResponseInterface}>
     */
    private array $history = [];

    public function test_it_builds_the_authorization_url(): void
    {
        $provider = $this->provider()
            ->setScopes(['account:write', 'trading'])
            ->setEnv('paper');

        $url = $provider->redirect()->getTargetUrl();
        $query = $this->query($url);

        $this->assertStringStartsWith('https://app.alpaca.markets/oauth/authorize?', $url);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-id', $query['client_id']);
        $this->assertSame('https://example.com/auth/callback', $query['redirect_uri']);
        $this->assertSame('account:write trading', $query['scope']);
        $this->assertSame('paper', $query['env']);
        $this->assertNotEmpty($query['state']);
    }

    public function test_it_omits_an_empty_scope_and_the_env_by_default(): void
    {
        $query = $this->query($this->provider()->redirect()->getTargetUrl());

        $this->assertArrayNotHasKey('scope', $query);
        $this->assertArrayNotHasKey('env', $query);
    }

    public function test_it_rejects_an_invalid_environment(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->provider()->setEnv('sandbox');
    }

    public function test_it_exchanges_the_code_and_maps_the_alpaca_account(): void
    {
        $provider = $this->providerWithResponses([
            $this->jsonResponse([
                'access_token' => 'access-token',
                'token_type' => 'bearer',
                'scope' => 'account:write trading',
            ]),
            $this->jsonResponse([
                'id' => 'e6fe16f3-64a4-4921-8928-cadf02f92f98',
                'account_number' => 'PA12345678',
                'status' => 'ACTIVE',
                'currency' => 'USD',
                'equity' => '103820.56',
                'buying_power' => '262113.632',
            ]),
        ], ['code' => 'auth-code']);

        $user = $provider->stateless()->user();

        $this->assertInstanceOf(AlpacaUser::class, $user);
        $this->assertSame('e6fe16f3-64a4-4921-8928-cadf02f92f98', $user->getId());
        $this->assertSame('PA12345678', $user->getNickname());
        $this->assertNull($user->getName());
        $this->assertNull($user->getEmail());
        $this->assertNull($user->getAvatar());
        $this->assertSame('access-token', $user->token);
        $this->assertSame(['account:write', 'trading'], $user->approvedScopes);
        $this->assertSame('PA12345678', $user->getAccountNumber());
        $this->assertSame('ACTIVE', $user->getAccountStatus());
        $this->assertSame('USD', $user->getCurrency());
        $this->assertSame('103820.56', $user->getEquity());
        $this->assertSame('262113.632', $user->getBuyingPower());
        $this->assertTrue($user->isActive());

        $this->assertCount(2, $this->history);

        $tokenRequest = $this->history[0]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://api.alpaca.markets/oauth/token', (string) $tokenRequest->getUri());
        $this->assertSame('application/x-www-form-urlencoded', $tokenRequest->getHeaderLine('Content-Type'));
        $this->assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'auth-code',
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'redirect_uri' => 'https://example.com/auth/callback',
        ], $this->form($tokenRequest));

        $accountRequest = $this->history[1]['request'];
        $this->assertSame('GET', $accountRequest->getMethod());
        $this->assertSame('https://api.alpaca.markets/v2/account', (string) $accountRequest->getUri());
        $this->assertSame('Bearer access-token', $accountRequest->getHeaderLine('Authorization'));
    }

    public function test_it_reads_a_paper_account_from_the_paper_api(): void
    {
        $provider = $this->providerWithResponses([
            $this->jsonResponse(['access_token' => 'access-token', 'token_type' => 'bearer']),
            $this->jsonResponse(['id' => 'paper-id', 'account_number' => 'PA12345678']),
        ], ['code' => 'auth-code']);

        $provider->setEnv('paper')->stateless()->user();

        $this->assertSame(
            'https://paper-api.alpaca.markets/v2/account',
            (string) $this->history[1]['request']->getUri()
        );
    }

    public function test_it_reads_a_live_account_from_the_live_api(): void
    {
        $provider = $this->providerWithResponses([
            $this->jsonResponse(['access_token' => 'access-token', 'token_type' => 'bearer']),
            $this->jsonResponse(['id' => 'live-id', 'account_number' => '123456789']),
        ], ['code' => 'auth-code']);

        $provider->setEnv('live')->stateless()->user();

        $this->assertSame(
            'https://api.alpaca.markets/v2/account',
            (string) $this->history[1]['request']->getUri()
        );
    }

    public function test_it_uses_a_known_token_without_a_state_check(): void
    {
        $provider = $this->providerWithResponses([
            $this->jsonResponse(['id' => 'live-id', 'account_number' => '123456789']),
        ]);

        $user = $provider->userFromToken('existing-token');

        $this->assertSame('live-id', $user->getId());
        $this->assertSame('existing-token', $user->token);
        $this->assertSame(
            'Bearer existing-token',
            $this->history[0]['request']->getHeaderLine('Authorization')
        );
    }

    public function test_it_throws_a_token_exception_when_alpaca_rejects_the_token(): void
    {
        $provider = $this->providerWithResponses([
            new Response(401, ['Content-Type' => 'application/json'], '{"message":"unauthorized."}'),
        ]);

        try {
            $provider->userFromToken('expired-token');
            $this->fail('Expected an AlpacaTokenException to be thrown.');
        } catch (AlpacaTokenException $exception) {
            $this->assertSame(401, $exception->getStatusCode());
            $this->assertStringContainsString('HTTP 401', $exception->getMessage());
            $this->assertStringContainsString('invalid or has expired', $exception->getMessage());
            $this->assertInstanceOf(RequestException::class, $exception->getPrevious());
        }
    }

    public function test_it_treats_a_forbidden_account_response_as_an_invalid_token(): void
    {
        $provider = $this->providerWithResponses([
            new Response(403, ['Content-Type' => 'application/json'], '{"message":"forbidden."}'),
        ]);

        $this->expectException(AlpacaTokenException::class);

        $provider->userFromToken('revoked-token');
    }

    public function test_it_does_not_wrap_other_account_errors(): void
    {
        $provider = $this->providerWithResponses([
            new Response(500, ['Content-Type' => 'application/json'], '{"message":"server error"}'),
        ]);

        $this->expectException(RequestException::class);

        $provider->userFromToken('access-token');
    }

    private function provider(array $query = []): AlpacaProvider
    {
        $request = Request::create('/auth/callback', 'GET', $query);
        $request->setLaravelSession(new Store('test', new ArraySessionHandler(120)));

        return new AlpacaProvider($request, 'client-id', 'client-secret', 'https://example.com/auth/callback');
    }

    private function providerWithResponses(array $responses, array $query = []): AlpacaProvider
    {
        $this->history = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return $this->provider($query)->setHttpClient(new Client(['handler' => $stack]));
    }

    private function jsonResponse(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body));
    }

    private function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function form(RequestInterface $request): array
    {
        parse_str((string) $request->getBody(), $form);

        return $form;
    }
}
