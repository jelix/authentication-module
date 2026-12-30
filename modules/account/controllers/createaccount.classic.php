<?php
/**
 * @author    Laurent Jouanneau
 * @copyright 2026 Laurent Jouanneau
 * @link      https://jelix.org
 * @license   MIT
 */

use Jelix\Authentication\Account\AccountCreation;
use Jelix\Authentication\Account\AccountCreationException;
use Jelix\Authentication\Account\AccountWorkflowAdapterForWorkflow;

/**
 * Pages of the `create_account` step of the authentication workflow: the user,
 * authenticated by an identity provider, has no account and creates it.
 */
class createaccountCtrl extends jController
{
    public $pluginParams = array(
        '*' => array('auth.required' => false),
    );

    const FORM = 'account~createaccount';

    /**
     * @var \Jelix\Authentication\Core\Workflow\Workflow
     */
    protected $workflow;

    /**
     * Check that we are in the create_account step of the authentication workflow.
     *
     * @return jResponse|null a response to return if we are not in the expected step
     */
    protected function checkWorkflow()
    {
        $this->workflow = jAuthentication::getAuthenticationWorkflow();
        if (!$this->workflow) {
            return $this->redirect('authcore~sign:in');
        }
        if (!$this->workflow->isCurrentStep('create_account')) {
            return $this->redirectToUrl($this->workflow->getCurrentStepUrl() ?: jUrl::get('authcore~sign:in'));
        }
        return null;
    }

    /**
     * The form belongs to the user of the identity provider: if another user
     * signs in with the same session, he should not see data of the previous one.
     */
    protected function getFormId()
    {
        return hash('sha256', json_encode(array(
            $this->workflow->getIdpId(),
            (string) $this->workflow->getTemporaryUser()->getIdpUserId()
        )));
    }

    /**
     * Displays the form to create the account.
     */
    public function form()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }

        $form = jForms::get(self::FORM, $this->getFormId());
        if (!$form) {
            $form = $this->createForm();
        }

        $rep = $this->getResponse('htmllogin');
        $rep->title = jLocale::get('account~account.create.page.title');

        $tpl = new jTpl();
        $tpl->assign('form', $form);
        $rep->body->assign('MAIN', $tpl->fetch('account~createaccount_form'));
        return $rep;
    }

    protected function createForm()
    {
        $authUser = $this->workflow->getTemporaryUser();
        $creation = new AccountCreation();

        $form = jForms::create(self::FORM, $this->getFormId());
        foreach ($creation->getInitialData($authUser) as $field => $value) {
            if ($form->getControl($field)) {
                $form->setData($field, $value);
            }
        }
        $form->setReadOnly('username', !$creation->isUsernameEditable($this->workflow->getIdpId(), $authUser));
        $form->setReadOnly('email', !$creation->isEmailEditable($authUser));
        return $form;
    }

    /**
     * Creates the account and links it to the identity provider.
     */
    public function save()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }

        if (!$this->request->isPostMethod()) {
            return $this->redirect('account~createaccount:form');
        }

        $form = jForms::fill(self::FORM, $this->getFormId());
        if (!$form || !$form->check()) {
            return $this->redirect('account~createaccount:form');
        }

        $data = array_filter($form->getAllData(), function ($name) use ($form) {
            $control = $form->getControl($name);
            return $control && $control->type != 'submit' && !$control->isReadOnly();
        }, ARRAY_FILTER_USE_KEY);

        $authUser = $this->workflow->getTemporaryUser();
        $creation = new AccountCreation();
        $errors = $creation->checkData($data, $this->workflow->getIdpId(), $authUser);
        if (!$errors) {
            try {
                $account = $creation->createAccount($data, $this->workflow->getIdpId(), $authUser);
            }
            catch (AccountCreationException $e) {
                return $this->cancelWorkflow($e->getMessage());
            }
            if (!$account) {
                $errors['username'] = jLocale::get('account~account.profile.modify.name.error');
            }
        }
        if ($errors) {
            foreach ($errors as $field => $message) {
                $form->setErrorOn($field, $message);
            }
            return $this->redirect('account~createaccount:form');
        }

        jForms::destroy(self::FORM, $this->getFormId());
        $this->workflow->setNewAccountToUser($account);
        (new AccountWorkflowAdapterForWorkflow())->notifySuccess($account);

        return $this->redirectToUrl($this->workflow->getNextAuthenticationUrl());
    }

    /**
     * The user does not want to create an account: the authentication is cancelled.
     */
    public function cancel()
    {
        $rep = $this->checkWorkflow();
        if ($rep) {
            return $rep;
        }
        return $this->cancelWorkflow(jLocale::get('account~account.create.cancelled'));
    }

    protected function cancelWorkflow($reason)
    {
        jForms::destroy(self::FORM, $this->getFormId());
        $this->workflow->cancel($reason);
        return $this->redirectToUrl($this->workflow->getNextAuthenticationUrl() ?: jUrl::get('authcore~sign:in'));
    }
}
