<?php
/**
 * @author Laurent Jouanneau
 * @copyright  2026 Laurent Jouanneau
 * @license    MIT
 */
namespace Jelix\Authentication\Account;

use Jelix\Authentication\Account\Notification\AuthenticationNotifier;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface;
use Jelix\Authentication\Core\Workflow\Step\StepException;
use Jelix\Authentication\Core\Workflow\WorkflowAction;
use Jelix\Authentication\Core\Workflow\WorkflowState;

class AccountWorkflowAdapterForWorkflow implements AccountWorkflowAdapterInterface
{

    protected Manager $accountManager;

    public function __construct()
    {
        $this->accountManager = new Manager();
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
        $isAccountAutoAttachmentAllowed = $this->isAccountAutoAttachmentAllowed();

        // search an existing account having the same username, using the same
        // username as the one used to create an account (claim mapping)
        // FIXME is it better to search by the email?
        $account = $this->accountManager->getAccountFromAuthUser($authUser);
        if ($account) {
            if (!$isAccountAutoAttachmentAllowed) {
                \jLog::log('search account: an account '.$account->getUserName().
                    ' exists but cannot be attached automatically to the idp '.$idpId, 'auth');
                throw new StepException(
                    \jLocale::get('account~account.error.account.exists.not.attached',
                        $authUser->getLogin())
                );
            }
            // check the status BEFORE attaching the account to the idp
            $this->checkAccountStatus($account, $authUser);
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
     * Indicates if an existing account having the same username as the
     * authenticated user, but not linked to the identity provider, can be
     * linked automatically to it.
     *
     * Configuration parameter: `accounts[autoAttachAccountOnLogin]`.
     * Disabled by default.
     */
    protected function isAccountAutoAttachmentAllowed() : bool
    {
        $config = \jApp::config()->accounts ?? [];
        return !empty($config['autoAttachAccountOnLogin']);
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

    protected function notifySuccess(Account $account)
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
