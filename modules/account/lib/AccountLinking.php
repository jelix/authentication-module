<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

namespace Jelix\Authentication\Account;

use Jelix\Authentication\Account\Notification\AccountLinkNotifier;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\Workflow\Step\StepException;
use Jelix\Authentication\RequestConfirmation\RequestException;
use Jelix\Authentication\RequestConfirmation\Requests;
use Jelix\Authentication\RequestConfirmation\UserRequest;

/**
 * Manage the link between an existing account and an identity provider, when
 * the link should be confirmed by the user with a code sent to the email of
 * the account.
 */
class AccountLinking
{
    /**
     * The account is never linked automatically: the authentication fails.
     */
    const MODE_OFF = 'off';

    /**
     * The account is linked after the user confirms it with a code sent by email
     */
    const MODE_EMAIL = 'email';

    /**
     * The account is linked automatically, without confirmation.
     */
    const MODE_AUTO = 'auto';

    /**
     * An existing account is searched by its username
     */
    const SEARCH_USERNAME = 'username';

    /**
     * An existing account is searched by its email
     */
    const SEARCH_EMAIL = 'email';

    /**
     * No existing account is searched
     */
    const SEARCH_OFF = 'off';

    /**
     * Maximum number of wrong codes before the request is cancelled
     */
    const MAX_ATTEMPTS = 5;

    const SESSION_ATTEMPTS_KEY = 'ACCOUNT_LINK_ATTEMPTS';

    protected Manager $accountManager;

    public function __construct(?Manager $accountManager = null)
    {
        $this->accountManager = $accountManager ?? new Manager();
    }

    /**
     * Gives the linking mode for the given identity provider.
     *
     * Configuration: `[accounts:linking]` section (idpId=mode), then
     * `accounts[accountLinkingOnLogin]`. Default is `email`.
     *
     * @param string $idpId
     * @return string one of MODE_* constants
     */
    public function getLinkingMode(string $idpId): string
    {
        $config = \jApp::config();
        $section = 'accounts:linking';
        $value = null;
        if (property_exists($config, $section) && is_array($config->$section)
            && array_key_exists($idpId, $config->$section)
        ) {
            $value = $config->$section[$idpId];
        }
        elseif (isset($config->accounts['accountLinkingOnLogin'])) {
            $value = $config->accounts['accountLinkingOnLogin'];
        }

        // ini files are read with INI_SCANNER_TYPED: off/on values are booleans
        if ($value === null || $value === '') {
            return self::MODE_EMAIL;
        }
        if ($value === false) {
            return self::MODE_OFF;
        }
        if ($value === true) {
            return self::MODE_AUTO;
        }
        if (in_array($value, [self::MODE_OFF, self::MODE_EMAIL, self::MODE_AUTO], true)) {
            return $value;
        }
        \jLog::log('Bad value for the account linking mode of the identity provider '.$idpId.': '.$value, 'warning');
        return self::MODE_OFF;
    }

    /**
     * Gives how to search an existing account for a user authenticated by the
     * given identity provider and not linked yet to an account.
     *
     * Configuration: `[accounts:search]` section (idpId=mode), then the value
     * given by the identity provider, then `accounts[accountSearchOnLogin]`.
     * Default is `email`.
     *
     * @param string $idpId
     * @param string|null $idpSearchMode the search mode indicated by the identity provider
     *                    (workflow feature `account.search`)
     * @return string one of SEARCH_* constants
     */
    public function getSearchMode(string $idpId, ?string $idpSearchMode = null): string
    {
        $config = \jApp::config();
        $section = 'accounts:search';
        $value = null;
        if (property_exists($config, $section) && is_array($config->$section)
            && array_key_exists($idpId, $config->$section)
        ) {
            $value = $config->$section[$idpId];
        }
        elseif ($idpSearchMode !== null && $idpSearchMode !== '') {
            $value = $idpSearchMode;
        }
        elseif (isset($config->accounts['accountSearchOnLogin'])) {
            $value = $config->accounts['accountSearchOnLogin'];
        }

        if ($value === null || $value === '') {
            return self::SEARCH_EMAIL;
        }
        // ini files are read with INI_SCANNER_TYPED: off value is a boolean
        if ($value === false) {
            return self::SEARCH_OFF;
        }
        if (in_array($value, [self::SEARCH_USERNAME, self::SEARCH_EMAIL, self::SEARCH_OFF], true)) {
            return $value;
        }
        \jLog::log('Bad value for the account search mode of the identity provider '.$idpId.': '.$value, 'warning');
        return self::SEARCH_OFF;
    }

    /**
     * @return \DateInterval the validity duration of the confirmation code
     */
    public function getCodeTTL(): \DateInterval
    {
        $ttl = intval(\jApp::config()->accounts['accountLinkingCodeTTL'] ?? 20);
        if ($ttl <= 0) {
            $ttl = 20;
        }
        return new \DateInterval('PT'.$ttl.'M');
    }

    /**
     * Creates a confirmation request and sends the code to the email of the account.
     *
     * @param Account $account the account to link
     * @param string $idpId
     * @param AuthUser $authUser the user authenticated by the identity provider
     * @return UserRequest
     * @throws StepException if the email cannot be sent
     */
    public function startLinking(Account $account, string $idpId, AuthUser $authUser): UserRequest
    {
        $requests = new Requests();
        $request = $requests->createRequest(
            UserRequest::TYPE_ACCOUNT_LINK,
            $account->getUserName(),
            $account->getEmail(),
            $this->getCodeTTL(),
            json_encode([
                'accountId' => $account->getAccountId(),
                'idpId' => $idpId,
                'idpUserId' => $authUser->getIdpUserId(),
            ])
        );

        $notifier = new AccountLinkNotifier();
        if (!$notifier->sendCode($account, $idpId, $request->getReadableRequestCode(), $this->getCodeTTL())) {
            $request->saveAsCancelled();
            throw new StepException(
                \jLocale::get('account~account.error.account.link.mail', $account->getUserName())
            );
        }
        \jLog::log('account link: a confirmation code has been sent for the account '.$account->getUserName().
            ' and the idp '.$idpId, 'auth');
        return $request;
    }

    /**
     * Gives the pending request corresponding to the given authenticated user.
     *
     * @return UserRequest|null null if the request does not exist, or does not correspond
     *                          to the given user or is not pending
     */
    public function getPendingRequest(string $requestId, string $idpId, AuthUser $authUser): ?UserRequest
    {
        if ($requestId == '') {
            return null;
        }
        $request = (new Requests())->getRequest($requestId);
        if (!$request || !$this->isRequestForUser($request, $idpId, $authUser)
            || !$request->hasStatus(UserRequest::STATUS_PENDING)
        ) {
            return null;
        }
        return $request;
    }

    /**
     * Verify the code and link the account to the identity provider.
     *
     * The account is set on the given AuthUser object.
     *
     * @return Account the linked account
     * @throws RequestException if the code is bad or expired, or if the request is not valid
     * @throws AccountLinkingException if there were too many wrong codes. The request is then cancelled.
     */
    public function confirmLinking(string $requestId, string $code, string $idpId, AuthUser $authUser): Account
    {
        $request = $this->getPendingRequest($requestId, $idpId, $authUser);
        if (!$request) {
            throw new RequestException(RequestException::CODE_EXPIRED_CODE);
        }

        try {
            $request = (new Requests())->checkRequest($requestId, $code);
        }
        catch (RequestException $e) {
            if ($e->getCode() == RequestException::CODE_BAD_CONFIRMATION_CODE
                && $this->incrementAttempts($requestId) >= self::MAX_ATTEMPTS
            ) {
                $request->saveAsCancelled();
                $this->clearAttempts($requestId);
                \jLog::log('account link: too many wrong codes for the account '.$request->getLogin().
                    ' and the idp '.$idpId, 'auth');
                throw new AccountLinkingException(
                    \jLocale::get('account~account.error.account.link.too.many.attempts')
                );
            }
            throw $e;
        }

        $content = json_decode($request->getContent(), true);
        $account = $this->accountManager->getAccountById($content['accountId']);
        if (!$account) {
            throw new RequestException(RequestException::CODE_EXPIRED_CODE);
        }

        $request->saveAsChecked();
        $request->saveAsConfirmed();
        $this->clearAttempts($requestId);

        $this->accountManager->attachAccountToIdp(
            $account->getAccountId(),
            $idpId,
            $authUser->getIdpUserId(),
            $authUser->getEmail() ?? '',
            $authUser->getAttribute('idpdata') ?? array(),
            true
        );
        $authUser->setAccount($account);
        \jLog::log('account link: the account '.$account->getUserName().' is now linked to the idp '.$idpId, 'auth');
        return $account;
    }

    /**
     * Cancel the given request, if it corresponds to the given user.
     */
    public function cancelLinking(string $requestId, string $idpId, AuthUser $authUser)
    {
        $request = $this->getPendingRequest($requestId, $idpId, $authUser);
        if ($request) {
            $request->saveAsCancelled();
        }
        $this->clearAttempts($requestId);
    }

    protected function isRequestForUser(UserRequest $request, string $idpId, AuthUser $authUser): bool
    {
        $content = json_decode($request->getContent() ?? '', true);
        return is_array($content)
            && isset($content['accountId'], $content['idpId'], $content['idpUserId'])
            && $content['idpId'] === $idpId
            && (string) $content['idpUserId'] === (string) $authUser->getIdpUserId();
    }

    protected function incrementAttempts(string $requestId): int
    {
        if (!isset($_SESSION[self::SESSION_ATTEMPTS_KEY][$requestId])) {
            $_SESSION[self::SESSION_ATTEMPTS_KEY][$requestId] = 0;
        }
        return ++$_SESSION[self::SESSION_ATTEMPTS_KEY][$requestId];
    }

    protected function clearAttempts(string $requestId)
    {
        unset($_SESSION[self::SESSION_ATTEMPTS_KEY][$requestId]);
    }

    /**
     * Hide a part of the email, to display it to the user.
     *
     * `john.doe@example.com` becomes `j*******@example.com`.
     */
    public static function maskEmail(string $email): string
    {
        $pos = mb_strpos($email, '@');
        if ($pos === false || $pos === 0) {
            return str_repeat('*', mb_strlen($email));
        }
        return mb_substr($email, 0, 1).str_repeat('*', max(1, $pos - 1)).mb_substr($email, $pos);
    }
}
