<?php

namespace SocialiteAlpaca;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\ProviderInterface;

class AlpacaProvider extends AbstractProvider implements ProviderInterface
{
    /**
     * The Alpaca environment used for the OAuth consent screen and API calls.
     */
    public const ENV_LIVE = 'live';

    public const ENV_PAPER = 'paper';

    /**
     * The endpoint users are redirected to in order to authorize the app.
     */
    protected const AUTHORIZE_URL = 'https://app.alpaca.markets/oauth/authorize';

    /**
     * The endpoint used to exchange an authorization code for an access token.
     *
     * Alpaca always exchanges codes here, regardless of the environment.
     */
    protected const TOKEN_URL = 'https://api.alpaca.markets/oauth/token';

    protected const LIVE_API_URL = 'https://api.alpaca.markets';

    protected const PAPER_API_URL = 'https://paper-api.alpaca.markets';

    /**
     * Alpaca expects scopes to be delimited by a space.
     *
     * @var string
     */
    protected $scopeSeparator = ' ';

    /**
     * Alpaca's documentation uses RFC 3986 encoded query strings.
     *
     * @var int
     */
    protected $encodingType = PHP_QUERY_RFC3986;

    /**
     * The Alpaca environment to authorize: "live", "paper", or null for both.
     */
    protected ?string $env = null;

    /**
     * Set the Alpaca environment to authorize and query.
     */
    public function setEnv(?string $env): static
    {
        if ($env !== null && ! in_array($env, [self::ENV_LIVE, self::ENV_PAPER], true)) {
            throw new InvalidArgumentException(
                'The Alpaca environment must be either ['.self::ENV_LIVE.'] or ['.self::ENV_PAPER.'].'
            );
        }

        $this->env = $env;

        return $this;
    }

    /**
     * Get the configured Alpaca environment.
     */
    public function getEnv(): ?string
    {
        return $this->env;
    }

    /**
     * {@inheritdoc}
     */
    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase(self::AUTHORIZE_URL, $state);
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenUrl()
    {
        return self::TOKEN_URL;
    }

    /**
     * {@inheritdoc}
     */
    protected function getCodeFields($state = null)
    {
        $fields = parent::getCodeFields($state);

        // Scope is optional for Alpaca; omit it rather than sending "scope=".
        if (($fields['scope'] ?? null) === '') {
            unset($fields['scope']);
        }

        if ($this->env !== null) {
            $fields['env'] = $this->env;
        }

        return $fields;
    }

    /**
     * {@inheritdoc}
     *
     * Only the parameters documented by Alpaca are sent. Custom parameters and
     * PKCE fields are not supported by the token endpoint.
     */
    protected function getTokenFields($code)
    {
        return [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUrl,
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        try {
            $response = $this->getHttpClient()->get($this->getAccountUrl(), [
                RequestOptions::HEADERS => [
                    'Authorization' => 'Bearer '.$token,
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (RequestException $exception) {
            $status = $exception->getResponse()?->getStatusCode();

            // Alpaca answers "unauthorized." for invalid or expired tokens.
            if ($status === 401 || $status === 403) {
                throw AlpacaTokenException::rejected($status, $exception);
            }

            throw $exception;
        }

        return json_decode((string) $response->getBody(), true);
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        // Alpaca does not expose a profile (email, name, avatar) through OAuth,
        // so the account itself is the only identity available.
        return (new AlpacaUser())->setRaw($user)->map([
            'id' => $user['id'] ?? null,
            'nickname' => $user['account_number'] ?? null,
            'name' => null,
            'email' => null,
            'avatar' => null,
        ]);
    }

    /**
     * Get the account endpoint for the configured environment.
     */
    protected function getAccountUrl(): string
    {
        $baseUrl = $this->env === self::ENV_PAPER
            ? self::PAPER_API_URL
            : self::LIVE_API_URL;

        return $baseUrl.'/v2/account';
    }
}
