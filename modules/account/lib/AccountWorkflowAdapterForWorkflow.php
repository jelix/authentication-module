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

        // no account linked to the given idp user:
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
        }
        else if ($this->isAccountCreationAllowed()) {
            // the user should fill a form to create the account, see getActionToCreateAccount()
            return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_CREATE;
        }
        else {
            return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND;
        }

        // we have an account without idp attached, let's attach it
        $this->accountManager->attachAccountToIdp(
            $account->getAccountId(),
            $idpId,
            $authUser->getIdpUserId(),
            $authUser->getEmail() ?? '',
            $authUser->getAttribute('idpdata') ?? array(),
            true);

        $authUser->setAccount($account);
        $this->notifySuccess($account);
        return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND;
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
     * Indicates if the authenticated user can create an account, with a form,
     * when he has no account.
     *
     * Configuration parameter: `accounts[autoCreateAccountOnLogin]`.
     */
    protected function isAccountCreationAllowed() : bool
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

    /**
     * Gives the action where the user should fill the form to create its account.
     *
     * @see \createaccountCtrl
     */
    public function getActionToCreateAccount(AuthUser $user) : ?WorkflowAction
    {
        return new WorkflowAction(
            \jUrl::get('account~createaccount:form'),
            [
                new \jSelectorActFast('classic', 'account', 'createaccount:form'),
                new \jSelectorActFast('classic', 'account', 'createaccount:save'),
                new \jSelectorActFast('classic', 'account', 'createaccount:cancel'),
            ]
        );
    }
}
