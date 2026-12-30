<?php
/**
* @copyright 2019-2026 Laurent Jouanneau and other contributors
* @license    MIT
*/

use Jelix\Authentication\Account\Manager;
use Jelix\Authentication\Account\Account;
use Jelix\Authentication\Account\ProfileViewPageEvent;
use Jelix\Authentication\Account\Notification\AuthenticationNotifier;

class profileCtrl extends jController {

    public $pluginParams = array( '*' => array( 'auth.required' => true ));

    function index() {
        $rep = $this->getResponse('html');

        $manager = new Manager();
        $currentUser = $manager->getCurrentUserAccount();
        $formId = $currentUser->getData('account_id');
        $form = jForms::get('account~profile_modify', $formId);
        if (!$form) {
            $form = jForms::create('account~profile_modify', $formId);
            if (!$form) {
                jMessage::add(jLocale::get('account.profile.modify.form.error'), 'error');

                return $rep;
            }
        }

        $form->initFromDao('account~accounts', $formId);
        $this->disableNotificationCtrlIfDenied($form);

        $tpl = new \jTpl();
        $tpl->assign('form', $form);
        $tpl->assign('allowDelete', $this->canAccountBeDeleted($currentUser));

        // ProfileViewPageEvent allowing to extend page content
        $profileEvent = new ProfileViewPageEvent($tpl);
        // add profile information view
        $profileEvent->addContent($tpl->fetch('profile_index'), 5);
        \jApp::services()->eventDispatcher()->dispatch($profileEvent);
        $rep->body->assign('MAIN', $profileEvent->buildContent());
    
        return $rep;
    }

    public function modify()
    {
        $rep = $this->getResponse('html');

        $manager = new Manager();
        $currentAccount = $manager->getCurrentUserAccount();

        $formId = $currentAccount->getData('account_id');
        $form = jForms::get('account~profile_modify', $formId);
        if (!$form) {
            $form = jForms::create('account~profile_modify', $formId);
            if (!$form) {
                jMessage::add(jLocale::get('account.profile.modify.form.error'), 'error');

                return $rep;
            }
        }

        $form->initFromDao('account~accounts', $formId);
        $this->disableNotificationCtrlIfDenied($form);

        $tpl = new jTpl();
        $tpl->assign('form', $form);
        $rep->body->assign('MAIN', $tpl->fetch('profile_modify'));
        return $rep;
    }

    public function save()
    {
        $rep = $this->getResponse('redirect');

        $manager = new Manager();
        $account = $manager->getCurrentUserAccount();
        if (!$account) {
            $rep->action = 'account~profile:index';

            return $rep;
        }
        $accountId = $account->getAccountId();
        $form = jForms::get('account~profile_modify', $accountId);

        if (!$form) {
            jMessage::add(jLocale::get('account.profile.modify.form.error'), 'error');
            $rep->action = 'account~profile:index';

            return $rep;
        }

        $form->initFromRequest();

        if (!$form->check()) {
            $rep->action = 'account~profile:modify';

            return $rep;
        }

        $newInfos = array_filter($form->getAllData(), function ($key) use ($form) {
            if ($form->getControl($key)->isReadOnly()) {
                return false;
            }
            return true ;
        }, ARRAY_FILTER_USE_KEY);

        // update account information into the session
        $updatedAccount = $manager->modifyAccount($newInfos,$accountId);

        $user = jAuthentication::getCurrentUser();
        $user->setAccount($updatedAccount);

        jForms::destroy('account~profile_modify', $accountId);
        $rep->action = 'account~profile:index';

        return $rep;
    }

    protected function disableNotificationCtrlIfDenied(jFormsBase $form) {
        $notifier = new AuthenticationNotifier();

        if (!$notifier->canUsersOverwriteNotifConf()) {
            $form->getControl('notify_auth_success')->deactivate();
        }
    }

    /**
     * Modules should allow explicitly the deletion, by responding to the event CanAccountBeDeleted
     */
    protected function canAccountBeDeleted(Account $account): bool
    {
        $evResponse = jEvent::notify('CanAccountBeDeleted', array('account' => $account));
        return (bool) $evResponse->allResponsesByKeyAreTrue('allowDelete');
    }

    /**
     * Displays the page to confirm the deletion of the account.
     */
    public function delete()
    {
        $account = (new Manager())->getCurrentUserAccount();
        if (!$account || !$this->canAccountBeDeleted($account)) {
            return $this->redirect('account~profile:index');
        }

        $rep = $this->getResponse('html');
        $tpl = new jTpl();
        $tpl->assign('form', jForms::create('account~profile_delete', $account->getAccountId()));
        $tpl->assign('deleteText', jLocale::get('account~account.profile.delete.text', $account->getUserName()));
        $rep->body->assign('MAIN', $tpl->fetch('account~profile_delete'));
        return $rep;
    }

    /**
     * Deletes the account, after the confirmation by the user.
     */
    public function confirmdelete()
    {
        $manager = new Manager();
        $account = $manager->getCurrentUserAccount();
        if (!$account || !$this->canAccountBeDeleted($account)) {
            return $this->redirect('account~profile:index');
        }

        // the form contains a token against CSRF, checked by jForms::fill()
        if (!$this->request->isPostMethod()
            || !jForms::fill('account~profile_delete', $account->getAccountId())
        ) {
            return $this->redirect('account~profile:delete');
        }
        jForms::destroy('account~profile_delete', $account->getAccountId());

        // records are read before deleting them. The ids of the user should be those of the links,
        // not those of the current session, which come from only one of identity providers.
        $idpAccountList = iterator_to_array($manager->searchIdpUsedByAccount($account->getAccountId()), false);
        foreach($idpAccountList as $idpAccount) {
            $idpId = $idpAccount->idp_id;
            $manager->detachAccountFromIdp($account->getAccountId(), $idpId, $idpAccount->idp_user_id);
            if ($idpId == 'loginpass') {
                /** @var loginpassIdentityProvider $loginpassIDP */
                $loginpassIDP = jAuthentication::manager()->getIdpById('loginpass');
                $backend = $loginpassIDP->getManager()->getBackendHavingUser($idpAccount->idp_user_id);
                if (!is_null($backend)) {
                    try{
                        $loginpassIDP->getManager()->deleteUser($idpAccount->idp_user_id, $backend->getRegisterKey());
                    } catch (\Exception $e) {
                        // Log ?
                    }
                }
            }
        }
        $manager->deleteAccount($account->getAccountId());
        $url = jAuthentication::signout();

        return $this->redirectToUrl($url);
    }
}
