<?php
/**
 * @author Laurent Jouanneau
 * @copyright  2026 Laurent Jouanneau
 * @license    MIT
 */
namespace Jelix\Authentication\Account;

use Jelix\Authentication\Account\Notification\AuthenticationNotifier;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityAttributes;
use Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface;
use Jelix\Authentication\Core\Workflow\Step\StepException;
use Jelix\Authentication\Core\Workflow\WorkflowAction;
use Jelix\Authentication\Core\Workflow\WorkflowState;

class AccountWorkflowAdapterForWorkflow implements AccountWorkflowAdapterInterface
{

    protected Manager $accountManager;

    protected AccountLinking $accountLinking;

    public function __construct()
    {
        $this->accountManager = new Manager();
        $this->accountLinking = new AccountLinking($this->accountManager);
    }

    public function searchAccount(WorkflowState $workflowState) : int
    {
        $idpId = $workflowState->getIdpId();
        $authUser = $workflowState->getTemporaryUser();

        $account = $this->accountManager->searchAccountByIdp($idpId, $authUser->getIdpUserId());
        if ($account) {
            $this->checkAccountStatus($account, $authUser);
            // the account should be set before calling updateAccountFromAuthUser()
            $authUser->setAccount($account);

            if ($workflowState->getWorkflowFeature(AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_UPDATE_ACCOUNT_AT_LOGIN)) {
                $account = $this->accountManager->updateAccountFromAuthUser($authUser);
            }
            $this->accountManager->updateAccountIdpUsage(
                $account->getAccountId(),
                $idpId,
                $authUser->getIdpUserId(),
                $authUser->getAttribute('idpdata')
            );

            $this->notifySuccess($account);
            return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND;
        }

        // a link between the account and the idp may exist, but is disabled:
        // we must not search or create another account
        $idpLink = $this->accountManager->getIdpLink($idpId, $authUser->getIdpUserId());
        if ($idpLink && !$idpLink->enabled) {
            throw new StepException(
                \jLocale::get('account~account.error.account.idp.disabled',
                    $authUser->getLogin())
            );
        }

        // no account linked to the given idp user
        $isAccountAutoCreationAllowed = $this->isAccountAutoCreationAllowed();

        // search an existing account having the same username or the same email
        $searchMode = $this->getSearchMode($workflowState);
        $account = $this->searchExistingAccount($authUser, $idpId, $searchMode);
        if ($account) {
            $linkingMode = $this->accountLinking->getLinkingMode($idpId);
            if ($linkingMode == AccountLinking::MODE_AUTO
                && $searchMode == AccountLinking::SEARCH_EMAIL
                && !$authUser->getAttribute(IdentityAttributes::EmailVerified)
            ) {
                // anybody could give the email of someone else to an identity provider
                // that does not verify emails: the user must confirm the link
                \jLog::log('search account: the email given by the idp '.$idpId.
                    ' is not verified, the link with the account '.$account->getUserName().
                    ' should be confirmed by email', 'auth');
                $linkingMode = AccountLinking::MODE_EMAIL;
            }
            if ($linkingMode == AccountLinking::MODE_OFF) {
                \jLog::log('search account: an account '.$account->getUserName().
                    ' exists but cannot be attached to the idp '.$idpId, 'auth');
                throw new StepException(
                    \jLocale::get('account~account.error.account.exists.not.attached',
                        $authUser->getLogin())
                );
            }
            // check the status BEFORE attaching the account to the idp
            $this->checkAccountStatus($account, $authUser);

            if ($linkingMode == AccountLinking::MODE_EMAIL) {
                if ($account->getEmail() == '') {
                    throw new StepException(
                        \jLocale::get('account~account.error.account.link.no.email',
                            $authUser->getLogin())
                    );
                }
                // the user should confirm that the account is its own, see getActionToLinkAccount()
                return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK;
            }
            $result = AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND;
        }
        else if ($isAccountAutoCreationAllowed) {
            // account not found, create it
            $account = $this->accountManager->createAccountFromAuthUser($authUser);
            if (!$account) {
                // the account may have been created in the meantime by a concurrent request
                throw new StepException(
                    \jLocale::get('account~account.error.no.account',
                        $authUser->getLogin())
                );
            }
            // XXX when there will be a form to complete Account information
            // $result = AccountManagerInterface::SEARCH_RESULT_ACCOUNT_TO_CREATE;
            $result = AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_CREATED;
        }
        else {
            return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND;
        }

        // we have a new account or an account without idp attached, let's attach it
        $this->accountManager->attachAccountToIdp(
            $account->getAccountId(),
            $idpId,
            $authUser->getIdpUserId(),
            $authUser->getEmail() ?? '',
            $authUser->getAttribute('idpdata') ?? array(),
            true);

        $authUser->setAccount($account);
        $this->notifySuccess($account);
        return $result;
    }

    /**
     * @return string one of AccountLinking::SEARCH_* constants
     */
    protected function getSearchMode(WorkflowState $workflowState) : string
    {
        return $this->accountLinking->getSearchMode(
            $workflowState->getIdpId(),
            $workflowState->getWorkflowFeature(AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_ACCOUNT_SEARCH)
        );
    }

    /**
     * Search an existing account corresponding to the authenticated user,
     * that is not linked to the identity provider.
     *
     * @param AuthUser $authUser
     * @param string $idpId
     * @param string $searchMode one of AccountLinking::SEARCH_* constants
     * @return Account|null
     * @throws StepException if several accounts have the email of the user
     */
    protected function searchExistingAccount(AuthUser $authUser, string $idpId, string $searchMode)
    {
        if ($searchMode == AccountLinking::SEARCH_USERNAME) {
            // same username as the one used to create an account (claim mapping)
            return $this->accountManager->getAccountFromAuthUser($authUser);
        }

        if ($searchMode == AccountLinking::SEARCH_EMAIL) {
            $accounts = $this->accountManager->getAccountsFromAuthUserEmail($authUser);
            if (count($accounts) > 1) {
                // we cannot know which account is the user's one
                \jLog::log('search account: several accounts have the email given by the idp '.
                    $idpId.' for the user '.$authUser->getLogin(), 'auth');
                throw new StepException(
                    \jLocale::get('account~account.error.account.email.ambiguous')
                );
            }
            return $accounts[0] ?? null;
        }

        return null;
    }

    /**
     * Indicates if an account can be created automatically when the
     * authenticated user has no account.
     *
     * Configuration parameter: `accounts[autoCreateAccountOnLogin]`.
     */
    protected function isAccountAutoCreationAllowed() : bool
    {
        $config = \jApp::config()->accounts ?? [];
        return !empty($config['autoCreateAccountOnLogin']);
    }

    /**
     * @throws StepException if the account is not valid
     */
    protected function checkAccountStatus(Account $account, AuthUser $authUser)
    {
        $status = $account->getData('status');
        if ($status !== null && $status < Manager::STATUS_VALID) {
            throw new StepException(
                \jLocale::get('account~account.error.account.disabled',
                    $authUser->getLogin())
            );
        }
    }

    /**
     * Sends a code to the email of the account, and gives the action where
     * the user should type this code.
     *
     * @see \linkaccountCtrl
     */
    public function getActionToLinkAccount(WorkflowState $workflowState) : ?WorkflowAction
    {
        $authUser = $workflowState->getTemporaryUser();
        // it should be the same account as the one found by searchAccount()
        $account = $this->searchExistingAccount(
            $authUser,
            $workflowState->getIdpId(),
            $this->getSearchMode($workflowState)
        );
        if (!$account) {
            throw new StepException(
                \jLocale::get('account~account.error.no.account', $authUser->getLogin())
            );
        }

        $request = $this->accountLinking->startLinking($account, $workflowState->getIdpId(), $authUser);

        return new WorkflowAction(
            \jUrl::get('account~linkaccount:code', array('request_id' => $request->getRequestId())),
            [
                new \jSelectorActFast('classic', 'account', 'linkaccount:code'),
                new \jSelectorActFast('classic', 'account', 'linkaccount:check'),
                new \jSelectorActFast('classic', 'account', 'linkaccount:cancel'),
            ]
        );
    }

    /**
     * Notify the user of a successful authentication, if he wants
     */
    public function notifySuccess(Account $account)
    {
        $notifier = new AuthenticationNotifier();
        $notifier->successAuth($account);
    }

    public function getActionToCreateAccount(AuthUser $user) : ?WorkflowAction
    {
        // XXX when there will be an form to complete Account information
        // the url to redirect immediately, to fill the account form
        /*
        $account = $user->getAccount();
        $formUrl = \jUrl::get('account~createaccount:form',
                        array('accountid'=>$account->getAccountId()));
        */
        // add this workflow action, by indicating the possible other action
        // after filling the form
        /*return new WorkflowAction($formUrl, [
            new \jSelectorActFast('classic', 'account', 'createaccount:save'),
        ]);
        */
        return null;
    }
}
