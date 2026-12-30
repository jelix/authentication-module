<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

namespace Jelix\Authentication\Account;

use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface;

/**
 * Creation of an account by a user authenticated by an identity provider, with
 * data given by the user into a form.
 */
class AccountCreation
{
    /**
     * Fields that the user cannot set
     */
    const PROTECTED_FIELDS = ['account_id', 'status', 'create_date', 'modify_date'];

    protected Manager $accountManager;

    public function __construct(?Manager $accountManager = null)
    {
        $this->accountManager = $accountManager ?? new Manager();
    }

    /**
     * Gives values to display into the form, from attributes given by the identity provider
     *
     * @return array account field => value
     */
    public function getInitialData(AuthUser $authUser): array
    {
        return $this->accountManager->getMappedFields($authUser);
    }

    /**
     * The user can give an email only if the identity provider does not give a valid one:
     * else he could take the email of someone else.
     */
    public function isEmailEditable(AuthUser $authUser): bool
    {
        return !\jFilter::isEmail($this->getInitialData($authUser)['email'] ?? '');
    }

    /**
     * The user cannot choose its username if the identity provider declares that its logins are
     * the usernames of accounts (loginpass for example), except if the username is already used.
     */
    public function isUsernameEditable(string $idpId, AuthUser $authUser): bool
    {
        return !$this->areLoginsUsernames($idpId)
            || $this->accountManager->accountExists($this->getInitialData($authUser)['username']);
    }

    protected function areLoginsUsernames(string $idpId): bool
    {
        $idp = \jAuthentication::manager()->getIdpById($idpId);
        $features = $idp ? $idp->getWorkflowFeatures() : [];
        $searchMode = $features[AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_ACCOUNT_SEARCH] ?? null;
        return $searchMode === AccountLinking::SEARCH_USERNAME;
    }

    /**
     * Check data given by the user
     *
     * @param array $data account field => value
     * @param string $idpId
     * @param AuthUser $authUser
     * @return string[] error messages. Keys are field names.
     */
    public function checkData(array $data, string $idpId, AuthUser $authUser): array
    {
        $errors = [];
        $data = $this->filterData($data, $idpId, $authUser);

        if (($data['username'] ?? '') === '') {
            $errors['username'] = \jLocale::get('jelix~formserr.js.err.required',
                \jLocale::get('account~account.profile.th.username'));
        }
        elseif ($this->accountManager->accountExists($data['username'])
            || $this->isReservedUsername($data['username'], $idpId, $authUser)
        ) {
            $errors['username'] = \jLocale::get('account~account.profile.modify.name.error');
        }

        if ($this->isEmailEditable($authUser)
            && count($this->accountManager->getAccountsByEmail($data['email'] ?? ''))
        ) {
            $errors['email'] = \jLocale::get('account~account.error.account.create.email.used');
        }
        return $errors;
    }

    /**
     * Creates the account and links it to the identity provider.
     *
     * Data should have been checked with checkData().
     *
     * @param array $data account field => value
     * @return Account|null null if the username is already used
     * @throws AccountCreationException if the user of the identity provider has already an account
     */
    public function createAccount(array $data, string $idpId, AuthUser $authUser): ?Account
    {
        if ($this->accountManager->getIdpLink($idpId, $authUser->getIdpUserId())) {
            // the account may have been created in the meantime, from another session
            throw new AccountCreationException(
                \jLocale::get('account~account.error.account.create.already.exists')
            );
        }

        return $this->accountManager->inTransaction(function () use ($data, $idpId, $authUser) {
            $account = $this->accountManager->createAccountFromAuthUser(
                $authUser,
                null,
                $this->filterData($data, $idpId, $authUser)
            );
            if ($account) {
                $this->accountManager->attachAccountToIdp(
                    $account->getAccountId(),
                    $idpId,
                    $authUser->getIdpUserId(),
                    $authUser->getEmail(),
                    $authUser->getAttribute('idpdata') ?? array(),
                    true
                );
                \jLog::log('account creation: the account '.$account->getUserName().
                    ' has been created and linked to the idp '.$idpId, 'auth');
            }
            return $account;
        });
    }

    /**
     * A username may have rights without having an account. The user should not get
     * these rights by choosing this username.
     *
     * Exception: the user keeps its own login, given by an identity provider which declares
     * that its logins are the usernames of accounts (loginpass for example, which may have
     * set rights from ldap groups before the creation of the account).
     */
    protected function isReservedUsername(string $username, string $idpId, AuthUser $authUser): bool
    {
        if (!$this->hasRights($username)) {
            return false;
        }
        if ($username !== $this->getInitialData($authUser)['username']) {
            return true;
        }
        return !$this->areLoginsUsernames($idpId);
    }

    /**
     * Indicates if the given username belongs to some groups of jAcl2
     */
    protected function hasRights(string $username): bool
    {
        if (!\jApp::isModuleEnabled('jacl2db')) {
            return false;
        }
        return \jDao::get('jacl2db~jacl2groupsofuser', 'jacl2_profile')->getUsersCount($username) > 0;
    }

    protected function filterData(array $data, string $idpId, AuthUser $authUser): array
    {
        $data = array_diff_key($data, array_flip(self::PROTECTED_FIELDS));
        if (!$this->isEmailEditable($authUser)) {
            unset($data['email']);
        }
        if (!$this->isUsernameEditable($idpId, $authUser)) {
            $data['username'] = $this->getInitialData($authUser)['username'];
        }
        foreach (['username', 'email'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        return $data;
    }
}
