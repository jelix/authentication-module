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

        $isNewAccount = false;
        $isAccountNewlyAttached = false;
        $account = $this->accountManager->searchAccountByIdp($idpId, $authUser->getIdpUserId());
        if ($account) {

            $result = AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND;

        } else {
            // no account found with the given idp, search an account without this idp
            $isAccountAutoCreationAllowed = false;
            if (isset(\jApp::config()->accounts['autoCreateAccountOnLogin']) &&
                \jApp::config()->accounts['autoCreateAccountOnLogin']) {
                $isAccountAutoCreationAllowed = true;
            }

            $account = $this->accountManager->getAccount($authUser->getLogin());
            if (!$account) {
                // account not found, create it if we can
                if ($isAccountAutoCreationAllowed) {
                    $account = $this->accountManager->createAccountFromAuthUser($authUser);
                    $isNewAccount = true;
                    // XXX when there will be an form to complete Account information
                    // $result = AccountManagerInterface::SEARCH_RESULT_ACCOUNT_TO_CREATE;
                    $result = AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_CREATED;
                }
                else {
                    return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND;
                }
            }
            else {
                $result = AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND;
            }

            // we have a new account or an account without idp attached, let's attach it
            if ($isAccountAutoCreationAllowed) {
                $isAccountNewlyAttached = true;
                $this->accountManager->attachAccountToIdp(
                    $account->getAccountId(),
                    $idpId,
                    $authUser->getIdpUserId(),
                    $account->getEmail(),
                    $authUser->getAttribute('idpdata') ?? array(),
                    true);
            }
            else {
                return AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND;
            }
        }

        if ($account) {

            $status = $account->getData('status');
            if ($status !== null && $status < Manager::STATUS_VALID) {
                throw new StepException(
                    \jLocale::get('account~account.error.account.disabled',
                        $authUser->getLogin())
                );
            }

            if (!$isNewAccount && !$isAccountNewlyAttached) {
                if ($workflowState->getWorkflowFeature(AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_UPDATE_ACCOUNT_AT_LOGIN)) {
                    $this->accountManager->updateAccountFromAuthUser($authUser);
                }
                $this->accountManager->updateAccountIdpUsage(
                    $account->getAccountId(),
                    $idpId,
                    $authUser->getIdpUserId(),
                    $authUser->getAttribute('idpdata')
                );
            }

            $authUser->setAccount($account);
            $notifier = new AuthenticationNotifier();
            $notifier->successAuth($account);
        }

        return $result;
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
