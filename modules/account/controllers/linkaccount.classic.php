<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

use Jelix\Authentication\Account\AccountLinking;
use Jelix\Authentication\Account\AccountLinkingException;
use Jelix\Authentication\Account\AccountWorkflowAdapterForWorkflow;
use Jelix\Authentication\RequestConfirmation\RequestException;

/**
 * Pages of the `link_account` step of the authentication workflow: the user
 * confirms with a code sent by email, that an existing account, not linked
 * yet to the identity provider, is its own account.
 */
class linkaccountCtrl extends jController
{
    public $pluginParams = array(
        '*' => array('auth.required' => false),
    );

    /**
     * @var \Jelix\Authentication\Core\Workflow\Workflow
     */
    protected $workflow;

    /**
     * Check that we are in the link_account step of the authentication workflow.
     *
     * @return jResponse|null a response to return if we are not in the expected step
     */
    protected function checkWorkflow()
    {
        $this->workflow = jAuthentication::getAuthenticationWorkflow();
        if (!$this->workflow) {
            return $this->redirect('authcore~sign:in');
        }
        if (!$this->workflow->isCurrentStep('link_account')) {
            return $this->redirectToUrl($this->workflow->getCurrentStepUrl() ?: jUrl::get('authcore~sign:in'));
        }
        return null;
    }

    /**
     * Displays the form to type the code received by email.
     */
    public function code()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }

        $requestId = $this->param('request_id');
        $linking = new AccountLinking();
        $request = $linking->getPendingRequest($requestId, $this->workflow->getIdpId(), $this->workflow->getTemporaryUser());
        if (!$request) {
            return $this->cancelWorkflow(jLocale::get('account~account.error.account.link.bad.request'));
        }

        $form = jForms::get('account~linkaccount_code');
        if (!$form) {
            $form = jForms::create('account~linkaccount_code');
        }

        $rep = $this->getResponse('htmllogin');
        $rep->title = jLocale::get('account~account.link.page.title');

        $tpl = new jTpl();
        $tpl->assign('form', $form);
        $tpl->assign('requestId', $requestId);
        $tpl->assign('linkText', jLocale::get('account~account.link.form.text', array(
            $request->getLogin(),
            AccountLinking::maskEmail($request->getEmail())
        )));
        $rep->body->assign('MAIN', $tpl->fetch('account~linkaccount_code'));
        return $rep;
    }

    /**
     * Verifies the code and links the account to the identity provider.
     */
    public function check()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }

        $requestId = $this->param('request_id');
        if (!$this->request->isPostMethod()) {
            return $this->redirect('account~linkaccount:code', array('request_id' => $requestId));
        }

        $form = jForms::fill('account~linkaccount_code');
        if (!$form || !$form->check()) {
            return $this->redirect('account~linkaccount:code', array('request_id' => $requestId));
        }

        $linking = new AccountLinking();
        try {
            $account = $linking->confirmLinking(
                $requestId,
                trim($form->getData('code')),
                $this->workflow->getIdpId(),
                $this->workflow->getTemporaryUser()
            );
        }
        catch (AccountLinkingException $e) {
            jForms::destroy('account~linkaccount_code');
            return $this->cancelWorkflow($e->getMessage());
        }
        catch (RequestException $e) {
            if ($e->getCode() == RequestException::CODE_EXPIRED_CODE) {
                jForms::destroy('account~linkaccount_code');
                return $this->cancelWorkflow($e->getMessage());
            }
            $form->setErrorOn('code', jLocale::get('account~account.error.account.link.bad.code'));
            return $this->redirect('account~linkaccount:code', array('request_id' => $requestId));
        }

        jForms::destroy('account~linkaccount_code');
        (new AccountWorkflowAdapterForWorkflow())->notifySuccess($account);

        return $this->redirectToUrl($this->workflow->getNextAuthenticationUrl());
    }

    /**
     * The user does not want to link the account: the authentication is cancelled.
     */
    public function cancel()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }
        $linking = new AccountLinking();
        $linking->cancelLinking($this->param('request_id', ''), $this->workflow->getIdpId(), $this->workflow->getTemporaryUser());
        jForms::destroy('account~linkaccount_code');
        return $this->cancelWorkflow(jLocale::get('account~account.link.cancelled'));
    }

    protected function cancelWorkflow($reason)
    {
        $this->workflow->cancel($reason);
        return $this->redirectToUrl($this->workflow->getNextAuthenticationUrl() ?: jUrl::get('authcore~sign:in'));
    }
}
