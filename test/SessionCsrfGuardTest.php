<?php

declare(strict_types=1);

namespace MezzioTest\Csrf;

use Mezzio\Csrf\SessionCsrfGuard;
use Mezzio\Session\Session;
use Mezzio\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

final class SessionCsrfGuardTest extends TestCase
{
    /** @var MockObject&SessionInterface */
    private SessionInterface $session;
    private SessionCsrfGuard $guard;

    protected function setUp(): void
    {
        $this->session = $this->createMock(SessionInterface::class);
        $this->guard   = new SessionCsrfGuard($this->session);
    }

    public static function keyNameProvider(): array
    {
        return [
            'default' => ['__csrf'],
            'custom'  => ['CSRF'],
        ];
    }

    #[DataProvider('keyNameProvider')]
    public function testGenerateTokenStoresTokenInSessionAndReturnsIt(string $keyName): void
    {
        $expected = '';
        $this->session->expects(self::atLeastOnce())->method('set')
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
            // case                    => [token,   key,      session token, assertion    ]
            'default-not-found'        => ['token', '__csrf', '',            'assertFalse'],
            'default-found-not-same'   => ['token', '__csrf', 'different',   'assertFalse'],
            'default-found-same'       => ['token', '__csrf', 'token',       'assertTrue'],
            'custom-not-found'         => ['token', 'CSRF',   '',            'assertFalse'],
            'custom-found-not-same'    => ['token', 'CSRF',   'different',   'assertFalse'],
            'custom-found-same'        => ['token', 'CSRF',   'token',       'assertTrue'],
            'default-empty-not-found'  => ['',      '__csrf', '',            'assertFalse'],
            'custom-empty-not-found'   => ['',      'CSRF',   '',            'assertFalse'],
            'default-empty-submitted'  => ['',      '__csrf', 'token',       'assertFalse'],
            'custom-empty-submitted'   => ['',      'CSRF',   'token',       'assertFalse'],
            'default-numeric-string'   => ['0',     '__csrf', '0',           'assertTrue'],
            'custom-numeric-string'    => ['0',     'CSRF',   '0',           'assertTrue'],
        ];
        // @codingStandardsIgnoreEnd
    }

    #[DataProvider('tokenValidationProvider')]
    public function testValidateTokenValidatesProvidedTokenAgainstOneStoredInSession(
        string $token,
        string $csrfKey,
        string $sessionTokenValue,
        string $assertion
    ): void {
        $this->session->expects(self::atLeastOnce())->method('get')->with($csrfKey, '')->willReturn($sessionTokenValue);
        $this->session->expects(self::atLeastOnce())->method('unset')->with($csrfKey);
        $this->$assertion($this->guard->validateToken($token, $csrfKey));
    }

    /**
     * Documented usage is `$token = $data['__csrf'] ?? '';`, so a request that
     * omits the CSRF field submits an empty string. That must never be accepted
     * when no token was ever generated/stored for the session.
     */
    public function testValidateTokenRejectsEmptyTokenWhenNoTokenIsStoredInSession(): void
    {
        $this->session->expects(self::once())->method('get')->with('__csrf', '')->willReturn('');
        $this->session->expects(self::once())->method('unset')->with('__csrf');

        self::assertFalse($this->guard->validateToken(''));
    }

    /**
     * A failed validation consumes the stored token, so a second request with
     * no CSRF field must still be rejected instead of matching the default ''.
     */
    public function testValidateTokenRejectsEmptyTokenAfterFailedValidationConsumesStoredToken(): void
    {
        $csrfKey     = '__csrf';
        $storedToken = 'token';

        $this->session->expects(self::exactly(2))->method('get')->with($csrfKey, '')
            ->willReturnOnConsecutiveCalls($storedToken, '');
        $this->session->expects(self::exactly(2))->method('unset')->with($csrfKey);

        self::assertFalse($this->guard->validateToken('', $csrfKey));
        self::assertFalse($this->guard->validateToken('', $csrfKey));
    }

    /**
     * End-to-end: a real session in which no form was ever loaded must reject
     * a tokenless POST (the documented `$data['__csrf'] ?? ''` usage).
     */
    public function testRealSessionRejectsTokenlessRequestWhenNoFormWasLoaded(): void
    {
        $guard = new SessionCsrfGuard(new Session([]));

        self::assertFalse($guard->validateToken(''));
    }

    /**
     * End-to-end: after a form was loaded, both the first and the second
     * tokenless POST must be rejected; validation consumes the stored token.
     */
    public function testRealSessionRejectsRepeatedTokenlessRequestsAfterFailedValidation(): void
    {
        $guard = new SessionCsrfGuard(new Session([]));
        $guard->generateToken();

        self::assertFalse($guard->validateToken(''));
        self::assertFalse($guard->validateToken(''));
    }

    /**
     * End-to-end: the correct token is accepted, but replaying it is not.
     */
    public function testRealSessionAcceptsCorrectTokenAndRejectsReplay(): void
    {
        $guard = new SessionCsrfGuard(new Session([]));
        $token = $guard->generateToken();

        self::assertTrue($guard->validateToken($token));
        self::assertFalse($guard->validateToken($token));
    }

    /**
     * get() is documented as `@return mixed`; a non-string stored value is
     * never equal (`===`) to a string token.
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
        $this->session->expects(self::exactly(3))->method('get')->with('__csrf', '')
            ->willReturn($storedToken);
        $this->session->expects(self::exactly(3))->method('unset')->with('__csrf');

        self::assertFalse($this->guard->validateToken(''));
        self::assertFalse($this->guard->validateToken('anything'));
        self::assertFalse($this->guard->validateToken('0'));
    }

    /**
     * An explicitly stored empty token is not a valid token either.
     */
    public function testRealSessionRejectsExplicitlyStoredEmptyToken(): void
    {
        $session = new Session([]);
        $session->set('__csrf', '');
        $guard = new SessionCsrfGuard($session);

        self::assertFalse($guard->validateToken(''));
    }

    /**
     * A failed validation consumes the stored token: submitting the correct
     * token afterwards must also fail.
     */
    public function testValidateTokenConsumesStoredTokenOnFailure(): void
    {
        $csrfKey     = '__csrf';
        $storedToken = 'token';

        $this->session->expects(self::exactly(2))->method('get')->with($csrfKey, '')
            ->willReturnOnConsecutiveCalls($storedToken, '');
        $this->session->expects(self::exactly(2))->method('unset')->with($csrfKey);

        self::assertFalse($this->guard->validateToken('', $csrfKey));
        self::assertFalse($this->guard->validateToken($storedToken, $csrfKey));
    }

    /**
     * Tokens are isolated per key, including the empty-token cases.
     */
    public function testRealSessionTokensAreIsolatedPerKey(): void
    {
        $session = new Session([]);
        $guard   = new SessionCsrfGuard($session);
        $custom  = $guard->generateToken('CSRF');

        self::assertFalse($guard->validateToken($custom, '__csrf'));
        self::assertFalse($guard->validateToken('', '__csrf'));
        self::assertTrue($guard->validateToken($custom, 'CSRF'));

        $default = $guard->generateToken();

        self::assertFalse($guard->validateToken($default, 'CSRF'));
        self::assertFalse($guard->validateToken('', 'CSRF'));
        self::assertTrue($guard->validateToken($default));
    }

    /**
     * Collaborator contract: get() uses the empty-string default and unset()
     * is called exactly once per validateToken() call, on success and failure.
     */
    public function testValidateTokenContractUsesEmptyDefaultAndOneUnsetPerCall(): void
    {
        $this->session->expects(self::exactly(2))->method('get')->with('__csrf', '')
            ->willReturnOnConsecutiveCalls('token', '');
        $this->session->expects(self::exactly(2))->method('unset')->with('__csrf');

        self::assertTrue($this->guard->validateToken('token'));
        self::assertFalse($this->guard->validateToken('token'));
    }
}
