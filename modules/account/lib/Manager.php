<?php
/**
 * @author alagroy
 * @copyright 2021-2026 Laurent Jouanneau and other contributors
 * @license    MIT
 */
namespace Jelix\Authentication\Account;

use jAuthentication;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityProviderInterface;

class Manager
{
    protected static $daoName = 'account~accounts';

    protected static $daoIdp = 'account~account_idp';

    protected $daoProfile;

    /**
     * @var ClaimMapping
     */
    protected $claimMapping;

    const STATUS_VALID = 1;
    const STATUS_INVALID = 0;
    const STATUS_DISABLED = -1;
    const STATUS_DELETED = -2;

    public function __construct($daoProfile = 'account', ?ClaimMapping $claimMapping = null)
    {
        $this->daoProfile = $daoProfile;

        if ($claimMapping === null) {
            $claimMapping = AccountServices::getClaimMapping();
        }
        $this->claimMapping = $claimMapping;
    }

    /**
     * Retrieves a registered account from the Dao.
     *
     * @param string $username The account's username
     *
     * @return Account|null An Account object containing the account's infos or null if the account doesn't exist.
     */
    public function getAccount($username)
    {
        $dao = \jDao::get(self::$daoName, $this->daoProfile);

        $record = $dao->findByUserName($username);
        if (!$record) {
            return null;
        }
        return new Account($record);
    }

    /**
     * Retrieves a registered account from its id.
     *
     * @param int $accountId
     * @return Account|null
     */
    public function getAccountById($accountId)
    {
        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $record = $dao->get($accountId);
        if (!$record) {
            return null;
        }
        return new Account($record);
    }

    /**
     * Retrieves the account having the username corresponding to the
     * given authenticated user, according to the claim mapping.
     *
     * It uses the same username as createAccountFromAuthUser().
     *
     * @param AuthUser $user
     * @return Account|null
     */
    public function getAccountFromAuthUser(AuthUser $user)
    {
        $mappedFields = $this->claimMapping->mapAuthUserToAccountFields($user);
        return $this->getAccount($mappedFields['username']);
    }

    /**
     * Retrieves accounts having the given email (case-insensitive).
     *
     * Emails are not unique, so several accounts may be returned.
     *
     * @param string $email
     * @return Account[]
     */
    public function getAccountsByEmail($email)
    {
        $accounts = [];
        if (trim($email) === '') {
            return $accounts;
        }
        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        foreach ($dao->findAllByEmail($email) as $record) {
            $accounts[] = new Account($record);
        }
        return $accounts;
    }

    /**
     * Retrieves accounts having the email corresponding to the
     * given authenticated user, according to the claim mapping.
     *
     * @param AuthUser $user
     * @return Account[]
     */
    public function getAccountsFromAuthUserEmail(AuthUser $user)
    {
        $mappedFields = $this->claimMapping->mapAuthUserToAccountFields($user);
        return $this->getAccountsByEmail($mappedFields['email'] ?? '');
    }

    /**
     * Creates an account object
     *
     * @return \jDaoRecordBase The record containing the account
     */
    public function createAccountRecordObject($userName, $email)
    {
        $newAccount = \jDao::createRecord(self::$daoName, $this->daoProfile);
        $newAccount->username = $userName;
        $newAccount->email = $email;
        $newAccount->status = self::STATUS_VALID;
        return $newAccount;
    }

    /**
     * Executes the given function into a transaction on the database of accounts
     *
     * @param callable $callback
     * @return mixed the value returned by the function
     */
    public function inTransaction(callable $callback)
    {
        $connection = \jDb::getConnection($this->daoProfile);
        $connection->beginTransaction();
        try {
            $result = $callback();
            $connection->commit();
            return $result;
        }
        catch (\Throwable $e) {
            $connection->rollback();
            throw $e;
        }
    }

    public function saveNewAccount($newAccount)
    {
        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $dao->insert($newAccount);
    }

    /**
     * @param AuthUser $user
     * @param \jDaoRecordBase|object $accountRecord
     * @param bool $splitName true if empty first name and last name should be filled from the name of the user
     * @return void
     */
    protected function updateNames(AuthUser $user, $login, $accountRecord, $splitName = true)
    {
        if ($splitName && empty($accountRecord->firstname) && empty($accountRecord->lastname)) {
            $displayName = $user->getName();
            if ($displayName && $displayName !== $login) {
                $names = explode(' ', $displayName, 2);
                if (count($names) > 1) {
                    $accountRecord->firstname = $names[0];
                    $accountRecord->lastname = $names[1];
                } else {
                    $accountRecord->firstname = '';
                    $accountRecord->lastname = $displayName;
                }
            }
        }

        if ($accountRecord->displayname == '') {
            if ($accountRecord->firstname && $accountRecord->lastname) {
                $accountRecord->displayname = $accountRecord->firstname . ' ' . $accountRecord->lastname;
            }
            else if ($accountRecord->firstname) {
                $accountRecord->displayname = $accountRecord->firstname;
            }
            else if ($accountRecord->lastname) {
                $accountRecord->displayname = $accountRecord->lastname;
            }
            else {
                $accountRecord->displayname = $login;
            }
        }

    }

    /**
     * Gives values of account fields corresponding to the authenticated user,
     * according to the claim mapping, as they would be stored into a new account.
     *
     * @param AuthUser $user
     * @return array associative array of account field => value
     */
    public function getMappedFields(AuthUser $user)
    {
        $fields = array_merge(
            ['firstname' => '', 'lastname' => '', 'displayname' => ''],
            $this->claimMapping->mapAuthUserToAccountFields($user)
        );
        $record = (object) $fields;
        $this->updateNames($user, $fields['username'], $record);
        return (array) $record;
    }

    /**
     * Creates a new account from the authenticated user
     *
     * Uses the claim-mapping configuration to map identity attributes
     * to account fields.
     *
     * @param AuthUser $user The user to create
     * @param int|null $status one of STATUS_* constants. Default is STATUS_VALID
     * @param array $fields values of account fields (given by the user for example),
     *                      that replace values coming from identity attributes.
     *
     * @return Account|null The new account or null if account already exists.
     */
    public function createAccountFromAuthUser(AuthUser $user, $status = null, array $fields = [])
    {
        $mappedFields = array_merge($this->claimMapping->mapAuthUserToAccountFields($user), $fields);

        $login = $mappedFields['username'];
        if ($this->accountExists($login)) {
            return null;
        }

        if ($status === null) {
            $status = self::STATUS_VALID;
        }

        $newAccount = $this->createAccountRecordObject($login, $mappedFields['email']);

        foreach ($mappedFields as $field => $value) {
            if ($field === 'username' || $field === 'email') {
                continue;
            }
            if (property_exists($newAccount, $field)) {
                $newAccount->$field = $value;
            }
        }

        // if names are given explicitly, even empty, do not guess them
        $splitName = !isset($fields['firstname']) && !isset($fields['lastname']);
        $this->updateNames($user, $login, $newAccount, $splitName);

        $newAccount->status = $status;
        $this->saveNewAccount($newAccount);
        return new Account($newAccount);
    }

    public function updateAccountFromAuthUser(AuthUser $user)
    {
        $account = $user->getAccount();
        if ($account === null) {
            return null;
        }

        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $accountRecord = $dao->get($account->getAccountId());
        if (!$accountRecord) {
            return null;
        }

        $mappedFields = $this->claimMapping->mapAuthUserToAccountFields($user);
        if (($mappedFields['email'] ?? '') === '') {
            // no email given by the idp: keep the email given by the user
            unset($mappedFields['email']);
        }
        foreach ($mappedFields as $field => $value) {
            if (in_array($field, ['account_id', 'username', 'status', 'notify_auth_success', 'create_date', 'modify_date'])) {
                continue;
            }
            if (property_exists($accountRecord, $field)) {
                $accountRecord->$field = $value;
            }
        }

        $this->updateNames($user, $user->getLogin(), $accountRecord);

        $dao->update($accountRecord);
        return new Account($accountRecord);
    }

    /**
     * Checks whether an account exists for the given name
     *
     * @param string $username The name to check
     * @return bool true if account exists
     */
    public function accountExists($username)
    {
        if ($this->getAccount($username)) {
            return true;
        }
        return false;
    }

    /**
     * Gives the up-to-date account of the authenticated user.
     *
     * The username of the account may be different from the login given by the
     * identity provider, so the account is the one set during the authentication.
     *
     * @return Account|null
     */
    public function getCurrentUserAccount()
    {
        $user = jAuthentication::getCurrentUser();
        if (!$user || !$user->getAccount()) {
            return null;
        }
        return $this->getAccountById($user->getAccount()->getAccountId());
    }

    /**
     * Modifies the information of a user
     *
     * @param array $newInfos An associative array containing the information to modify and their new values
     * @param int|string $accountId the account id of the user to modify
     *
     * @return Account|false False if an error occurred, else a new Account object with the updated information
     */
    public function modifyAccount($newInfos, $accountId)
    {
        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $record = $dao->get($accountId);
        if (!$record) {
            return false;
        }

        foreach ($newInfos as $prop => $value) {
            $record->$prop = $value;
        }

        $dao->update($record);
        return new Account($record);
    }

    public function getAccountList()
    {
        return \jDao::get(self::$daoName, $this->daoProfile)->findAll();
    }

    /**
     * Search the account linked to the given IDP user.
     *
     * Links that are disabled (account_idp.enabled) are ignored.
     *
     * @param string $idpId
     * @param string $IdpUserId
     * @return null|Account
     */
    public function searchAccountByIdp($idpId, $IdpUserId)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $accIdp = $daoIdp->findByIdpAndUser($idpId, $IdpUserId);
        if (!$accIdp) {
            \jLog::log('search account: no account-idp for '.$idpId. ' - '. $IdpUserId, 'auth');
            return null;
        }

        if (!$accIdp->enabled) {
            \jLog::log('search account: account-idp disabled for '.$idpId. ' - '. $IdpUserId, 'auth');
            return null;
        }

        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $record = $dao->get($accIdp->account_id);
        if (!$record) {
            \jLog::log('search account: no account for account id '.$accIdp->account_id, 'auth');
            return null;
        }
        return new Account($record);
    }

    /**
     * @param integer $accountId
     * @return \Iterator
     */
    public function searchIdpUsedByAccount($accountId)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $list = $daoIdp->findByAccount($accountId);
        return $list;
    }

    /**
     * @param integer $accountId
     * @param string $idpId
     * @return bool
     */
    public function isAccountUsingIdp($accountId, $idpId)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $accIdp = $daoIdp->findByIdpAndAccount($idpId, $accountId);
        if ($accIdp) {
            return true;
        }
        return false;
    }

    /**
     * @param integer $accountId
     * @param string $idpId
     * @param string $authUserId
     * @param string $authUserEmail
     * @param object|array $idpData
     * @return void
     */
    public function attachAccountToIdp($accountId, $idpId, $authUserId, $authUserEmail, $idpData = [], $firstUse = false)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $recordIdp = $daoIdp->createRecord();
        $recordIdp->idp_id = $idpId;
        $recordIdp->idp_user_id = $authUserId;
        $recordIdp->account_id = $accountId;
        $recordIdp->idp_user_email = $authUserEmail;
        $recordIdp->enabled = true;
        $recordIdp->idp_data = json_encode($idpData);
        if ($firstUse) {
            $recordIdp->first_used = $recordIdp->last_used = date('Y-m-d H:i:s');
            $recordIdp->usage_count = 1;
        }
        $daoIdp->insert($recordIdp);
    }

    public function updateAccountIdpUsage($accountId, $idpId, $authUserId, $idpData=null)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $recordIdp = $daoIdp->get([$idpId, $authUserId, $accountId]);
        if (!$recordIdp) {
            throw new \jException('account.manager.idp.not_found');
        }
        if ($recordIdp->first_used == '') {
            $recordIdp->first_used = date('Y-m-d H:i:s');
        }
        $recordIdp->last_used = date('Y-m-d H:i:s');
        $recordIdp->usage_count++;
        if ($idpData !== null) {
            $recordIdp->idp_data = json_encode($idpData);
        }
        $daoIdp->update($recordIdp);
    }

    /**
     * @param integer $accountId
     * @param string $idpId
     * @param string $authUserId
     * @return void
     * @throws \jException
     */
    public function detachAccountFromIdp($accountId, $idpId, $authUserId)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $daoIdp->delete([$idpId, $authUserId, $accountId]);
    }

    public function deleteAccount($accountId)
    {
        $dao = \jDao::get(self::$daoName, $this->daoProfile);
        $dao->delete($accountId);
    }

    /**
     * Returns the full account_idp record for a given IDP and user.
     *
     * Gives access to all fields including idp_data, enabled,
     * idp_user_email, usage_count, etc.
     *
     * @param string $idpId
     * @param string $authUserId
     * @return \jDaoRecordBase|null
     */
    public function getIdpLink($idpId, $authUserId)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        return $daoIdp->findByIdpAndUser($idpId, $authUserId);
    }

    /**
     * Updates properties on the account_idp record for a given IDP and user.
     *
     * If a property value is an array or object, it will be JSON-encoded
     * (useful for idp_data).
     *
     * @param string $idpId
     * @param string $authUserId
     * @param array $properties associative array of property names and values
     * @return bool true if the record was found and updated
     */
    public function updateIdpLink($idpId, $authUserId, array $properties)
    {
        $daoIdp = \jDao::get(self::$daoIdp, $this->daoProfile);
        $accIdp = $daoIdp->findByIdpAndUser($idpId, $authUserId);
        if (!$accIdp) {
            return false;
        }

        foreach ($properties as $prop => $value) {
            if (is_array($value) || is_object($value)) {
                $value = json_encode($value);
            }
            $accIdp->$prop = $value;
        }

        $daoIdp->update($accIdp);
        return true;
    }
}
