<?php

/**
 * @author   Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link     http://jelix.org
 * @licence MIT
 */

namespace Jelix\Authentication\Core\Workflow;

use Jelix\Authentication\Core\AuthSession\AuthUser;

/**
 * Interface for object managing accounts and used during the workflow authentication
 *
 * The object should be implemented by modules managing accounts. The class
 * should be declared into the `accountWorkflowAdapter` configuration parameter (section `authentication`)
 */
interface AccountWorkflowAdapterInterface
{
    /**
     * indicate to the authentication workflow that the account should be updated at each login, with data provided
     * into the AuthUser object
     * @see WorkflowState::getWorkflowFeature()
     */
    const WORKFLOW_FEATURE_UPDATE_ACCOUNT_AT_LOGIN = 'account.update';

    /**
     * indicate to the account management how to search an existing account
     * for a user that is not linked yet to an account: `'username'`, `'email'` or `'off'`.
     * The configuration of the account management may override it.
     * @see WorkflowState::getWorkflowFeature()
     */
    const WORKFLOW_FEATURE_ACCOUNT_SEARCH = 'account.search';

    /**
     * result of searchAccount(): no account corresponding to the authenticated user
     * It will result as an authentication failure
     */
    const SEARCH_RESULT_ACCOUNT_NOT_FOUND = 0;

    /**
     * result of searchAccount(): an account corresponding to the authenticated user has been found
     */
    const SEARCH_RESULT_ACCOUNT_FOUND = 1;

    /**
     * result of searchAccount(): an account corresponding to the authenticated user has been created directly
     */
    const SEARCH_RESULT_ACCOUNT_CREATED = 3;

    /**
     * result of searchAccount(): an account corresponding to the authenticated user should be created and
     * needs user inputs
     */
    const SEARCH_RESULT_ACCOUNT_TO_CREATE = 4;

    /**
     * Result of searchAccount(): account management is not supported.
     * It will result as an authentication success
     */
    const SEARCH_RESULT_ACCOUNT_NOT_SUPPORTED = 5;

    /**
     * Result of searchAccount(): an existing account corresponds to the authenticated user,
     * but it is not linked yet to the identity provider. The link should be confirmed
     * by the user (see getActionToLinkAccount()) before the account is given to the user.
     */
    const SEARCH_RESULT_ACCOUNT_TO_LINK = 6;

    /**
     * Search an account for the temporary user indicated into the workflow state.
     *
     * If an account is found or created, it should be set on the temporary user object.
     * If the user should be redirected to some pages (like a form to create an account),
     * the WorkflowState object should be used to indicate the actions (see `setActions()`).
     *
     * @param WorkflowState $workflowState
     * @return int one of the SEARCH_RESULT_* constants
     */
    public function searchAccount(WorkflowState $workflowState) : int;

    /**
     *
     * When an account has to be created with some controllers (searchAccount has returned SEARCH_RESULT_ACCOUNT_TO_CREATE),
     * this method should return all the action involved into the account creation
     *
     * It is called once, when the `create_account` step starts. The controller of the action
     * should give the created account to `Workflow::setNewAccountToUser()`, and then
     * redirect the user to `Workflow::getNextAuthenticationUrl()`.
     *
     * If it returns null, the step is considered as done.
     *
     * @param AuthUser $user
     *
     * @return WorkflowAction|null
     */
    public function getActionToCreateAccount(AuthUser $user) : ?WorkflowAction;

    /**
     * When an existing account has to be linked to the identity provider (searchAccount has
     * returned SEARCH_RESULT_ACCOUNT_TO_LINK), this method should prepare the confirmation
     * of the link (for example by sending a code by email) and should return the action
     * where the user confirms the link.
     *
     * It is called once, when the `link_account` step starts. The controller of the action
     * should set the account on the temporary user when the link is confirmed, and then
     * redirect the user to `Workflow::getNextAuthenticationUrl()`.
     *
     * If it returns null, the step is considered as done.
     *
     * @param WorkflowState $workflowState
     * @return WorkflowAction|null
     */
    public function getActionToLinkAccount(WorkflowState $workflowState) : ?WorkflowAction;

}
