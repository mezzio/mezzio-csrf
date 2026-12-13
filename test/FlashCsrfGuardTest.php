<?php

declare(strict_types=1);

namespace MezzioTest\Csrf;

use Mezzio\Csrf\FlashCsrfGuard;
use Mezzio\Flash\FlashMessages;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

final class FlashCsrfGuardTest extends TestCase
{
    /** @var MockObject&FlashMessagesInterface  */
    private FlashMessagesInterface $flash;
    private FlashCsrfGuard $guard;

    protected function setUp(): void
    {
        $this->flash = $this->createMock(FlashMessagesInterface::class);
        $this->guard = new FlashCsrfGuard($this->flash);
    }

    public static function keyNameProvider(): array
    {
        return [
            'default' => ['__csrf'],
            'custom'  => ['CSRF'],
        ];
    }

    #[DataProvider('keyNameProvider')]
    public function testGenerateTokenStoresTokenInFlashAndReturnsIt(string $keyName): void
    {
        $expected = '';
        $this->flash->expects(self::atLeastOnce())->method('flash')
            ->with(
                $keyName,
                $this->callback(function ($token) use (&$expected): bool {
                    $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);
                    $expected = $token;
                    return true;
                })
            );

        $token = $this->guard->generateToken($keyName);
        $this->assertSame($expected, $token);
    }

    public static function tokenValidationProvider(): array
    {
        // @codingStandardsIgnoreStart
        return [
            // case                   => [token,   key,      flash token, assertion    ]
            'default-not-found'       => ['token', '__csrf', '',          'assertFalse'],
            'default-found-not-same'  => ['token', '__csrf', 'different', 'assertFalse'],
            'default-found-same'      => ['token', '__csrf', 'token',     'assertTrue'],
            'custom-not-found'        => ['token', 'CSRF',   '',          'assertFalse'],
            'custom-found-not-same'   => ['token', 'CSRF',   'different', 'assertFalse'],
            'custom-found-same'       => ['token', 'CSRF',   'token',     'assertTrue'],
            'default-empty-not-found' => ['',      '__csrf', '',          'assertFalse'],
            'custom-empty-not-found'  => ['',      'CSRF',   '',          'assertFalse'],
            'default-empty-submitted' => ['',      '__csrf', 'token',     'assertFalse'],
            'custom-empty-submitted'  => ['',      'CSRF',   'token',     'assertFalse'],
            'default-numeric-string'  => ['0',     '__csrf', '0',         'assertTrue'],
            'custom-numeric-string'   => ['0',     'CSRF',   '0',         'assertTrue'],
        ];
        // @codingStandardsIgnoreEnd
    }

    #[DataProvider('tokenValidationProvider')]
    public function testValidateTokenValidatesProvidedTokenAgainstOneStoredInFlash(
        string $token,
        string $csrfKey,
        string $flashTokenValue,
        string $assertion
    ): void {
        $this->flash->expects(self::atLeastOnce())
                    ->method('getFlash')
                    ->with($csrfKey, '')
                    ->willReturn($flashTokenValue);
        $this->$assertion($this->guard->validateToken($token, $csrfKey));
    }

    /**
     * Documented usage is `$token = $data['__csrf'] ?? '';`, so a request that
     * omits the CSRF field submits an empty string. That must never be accepted
     * when no token was ever flashed for the next request.
     */
    public function testValidateTokenRejectsEmptyTokenWhenNoFlashTokenIsPresent(): void
    {
        $this->flash->expects(self::once())
                    ->method('getFlash')
                    ->with('__csrf', '')
                    ->willReturn('');

        self::assertFalse($this->guard->validateToken(''));
    }

    /**
     * End-to-end: with real flash messages, no flashed token means an empty
     * submitted token (tokenless POST) must be rejected.
     */
    public function testRealFlashGuardRejectsTokenlessRequestWhenNoTokenWasFlashed(): void
    {
        $guard = new FlashCsrfGuard(FlashMessages::createFromSession(new Session([])));

        self::assertFalse($guard->validateToken(''));
    }

    /**
     * End-to-end across realistic flash hops. A token flashed via flash() only
     * becomes available on the next hop (a fresh FlashMessages from the same
     * session), and expires after that hop.
     */
    public function testRealFlashGuardRejectsTokenlessPostAfterFlashTokenExpires(): void
    {
        $session = new Session([]);

        // Hop 1: a form is rendered, and the token is flashed for the next hop.
        $formGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        $token     = $formGuard->generateToken();

        // Hop 2: flash messages are prepared from the session and available.
        $postGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($postGuard->validateToken(''));
        self::assertTrue($postGuard->validateToken($token));

        // Hop 3: the flash message expired; a replay and a tokenless POST
        // must both be rejected.
        $replayGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($replayGuard->validateToken($token));
        self::assertFalse($replayGuard->validateToken(''));
    }

    /**
     * flashNow() makes a value available during the current request (with
     * hops=0 it is not persisted for the next hop), per the vendor
     * FlashMessages implementation.
     */
    public function testRealFlashGuardRejectsTokenlessPostAfterFlashNowExpires(): void
    {
        $session = new Session([]);
        $flash   = FlashMessages::createFromSession($session);

        $flash->flashNow('__csrf', 'token', 0);
        $guard = new FlashCsrfGuard($flash);
        self::assertTrue($guard->validateToken('token'));
        self::assertFalse($guard->validateToken(''));

        // Next hop: no flash value exists, so the tokenless POST is rejected.
        $nextGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($nextGuard->validateToken(''));
    }

    /**
     * getFlash() is documented as `@return mixed`; a non-string stored value
     * is never equal (`===`) to a string token.
     *
     * @return array<string, array{mixed}>
     */
    public static function nonStringStoredTokenProvider(): array
    {
        return [
            'null'     => [null],
            'false'    => [false],
            'zero'     => [0],
            'array'    => [[]],
            'stdClass' => [new stdClass()],
        ];
    }

    #[DataProvider('nonStringStoredTokenProvider')]
    public function testValidateTokenRejectsNonStringStoredTokensWithoutTypeError(mixed $storedToken): void
    {
        $this->flash->expects(self::exactly(3))
                    ->method('getFlash')
                    ->with('__csrf', '')
                    ->willReturn($storedToken);

        self::assertFalse($this->guard->validateToken(''));
        self::assertFalse($this->guard->validateToken('anything'));
        self::assertFalse($this->guard->validateToken('0'));
    }

    /**
     * An explicitly flashed empty token is not a valid token either.
     */
    public function testRealFlashGuardRejectsExplicitlyFlashedEmptyToken(): void
    {
        $flash = FlashMessages::createFromSession(new Session([]));
        $flash->flashNow('__csrf', '', 0);
        $guard = new FlashCsrfGuard($flash);

        self::assertFalse($guard->validateToken(''));
    }

    /**
     * Tokens are isolated per key across realistic flash hops, including the
     * empty-token cases after the flash messages expire.
     */
    public function testRealFlashTokensAreIsolatedPerKey(): void
    {
        $session = new Session([]);

        // Hop 1: a token is generated under the custom key.
        $formGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        $custom    = $formGuard->generateToken('CSRF');

        // Hop 2: it is available, but only under the custom key.
        $guard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($guard->validateToken($custom, '__csrf'));
        self::assertFalse($guard->validateToken('', '__csrf'));
        self::assertTrue($guard->validateToken($custom, 'CSRF'));

        // Hop 3: a default-key token is available, but not under the custom key.
        $default   = $guard->generateToken();
        $nextGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($nextGuard->validateToken($default, 'CSRF'));
        self::assertFalse($nextGuard->validateToken('', 'CSRF'));
        self::assertTrue($nextGuard->validateToken($default));

        // Hop 4: no flash values remain; empty tokens are rejected for both keys.
        $lastGuard = new FlashCsrfGuard(FlashMessages::createFromSession($session));
        self::assertFalse($lastGuard->validateToken('', '__csrf'));
        self::assertFalse($lastGuard->validateToken('', 'CSRF'));
    }

    /**
     * Collaborator contract: getFlash() uses the empty-string default on every
     * validateToken() call (the flash guard has no unset() collaborator call).
     */
    public function testValidateTokenContractUsesEmptyDefaultOnEveryCall(): void
    {
        $this->flash->expects(self::exactly(2))
                    ->method('getFlash')
                    ->with('__csrf', '')
                    ->willReturnOnConsecutiveCalls('token', '');

        self::assertTrue($this->guard->validateToken('token'));
        self::assertFalse($this->guard->validateToken(''));
    }
}
