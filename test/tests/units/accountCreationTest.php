<?php

use Jelix\Authentication\Account\AccountCreation;
use Jelix\Authentication\Account\AccountCreationException;
use Jelix\Authentication\Account\AccountWorkflowAdapterForWorkflow;
use Jelix\Authentication\Account\Manager;
use Jelix\Authentication\Core\Acl2Adapter;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityAttributes;
use Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface;
use Jelix\Authentication\Core\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

class accountCreationTest extends TestCase
{
    const USERS = ['create_test_user', 'create_test_other'];

    protected $savedAccountsConfig;

    public function setUp(): void
    {
        $this->savedAccountsConfig = jApp::config()->accounts ?? null;
        jApp::config()->accounts = ['autoCreateAccountOnLogin' => true];
        $_SESSION = [];
        // jUrl needs a coordinator
        jApp::saveContext();
        jApp::setCoord(new jCoordinator('', false));
        $this->deleteAccounts();
    }

    public function tearDown(): void
    {
        $this->deleteAccounts();
        jApp::restoreContext();
        jApp::config()->accounts = $this->savedAccountsConfig;
    }

    protected function deleteAccounts()
    {
        $manager = new Manager();
        foreach (self::USERS as $username) {
            $account = $manager->getAccount($username);
            if ($account) {
                jDb::getConnection()->exec('DELETE FROM account_idp WHERE account_id = '.intval($account->getAccountId()));
                $manager->deleteAccount($account->getAccountId());
            }
        }
    }

    protected function getAuthUser($email = 'create_test_user@example.com')
    {
        return new AuthUser('create-1', array(
            IdentityAttributes::UserName => 'create_test_user',
            IdentityAttributes::DisplayName => 'John Doe',
            IdentityAttributes::Email => $email,
        ));
    }

    protected function createOtherAccount()
    {
        $manager = new Manager();
        $manager->saveNewAccount($manager->createAccountRecordObject('create_test_other', 'create_test_other@example.com'));
    }

    public function testSearchAccountDoesNotCreateAccount()
    {
        $authUser = $this->getAuthUser();
        $adapter = new AccountWorkflowAdapterForWorkflow();
        $state = new WorkflowState($authUser, 'extidp');

        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_CREATE, $adapter->searchAccount($state));
        $this->assertNull($authUser->getAccount());
        $manager = new Manager();
        $this->assertNull($manager->getAccount('create_test_user'));
        $this->assertEmpty($manager->getIdpLink('extidp', 'create-1'));

        jApp::config()->accounts = ['autoCreateAccountOnLogin' => false];
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND, $adapter->searchAccount($state));
    }

    public function testActionToCreateAccount()
    {
        $action = (new AccountWorkflowAdapterForWorkflow())->getActionToCreateAccount($this->getAuthUser());
        $this->assertEquals(jUrl::get('account~createaccount:form'), $action->getUrl());
        foreach (['form', 'save', 'cancel'] as $method) {
            $this->assertTrue($action->isValidAction(new jSelectorActFast('classic', 'account', 'createaccount:'.$method)));
        }
        $this->assertFalse($action->isValidAction(new jSelectorActFast('classic', 'account', 'profile:index')));
    }

    public function testInitialData()
    {
        $data = (new AccountCreation())->getInitialData($this->getAuthUser());
        $this->assertEquals('create_test_user', $data['username']);
        $this->assertEquals('John', $data['firstname']);
        $this->assertEquals('Doe', $data['lastname']);
        $this->assertEquals('John Doe', $data['displayname']);
        $this->assertEquals('create_test_user@example.com', $data['email']);
    }

    public function testCheckData()
    {
        $this->createOtherAccount();
        $creation = new AccountCreation();
        $authUser = $this->getAuthUser();

        $this->assertEquals([], $creation->checkData(['username' => 'create_test_user'], 'extidp', $authUser));
        $this->assertEquals(['username'], array_keys($creation->checkData(['username' => ' '], 'extidp', $authUser)));
        $this->assertEquals(['username'], array_keys($creation->checkData(['username' => ' create_test_other '], 'extidp', $authUser)));

        // the email is given by the user
        $this->assertFalse($creation->isEmailEditable($authUser));
        $authUser = $this->getAuthUser('');
        $this->assertTrue($creation->isEmailEditable($authUser));
        $data = ['username' => 'create_test_user', 'email' => 'Create_Test_Other@example.com'];
        $this->assertEquals(['email'], array_keys($creation->checkData($data, 'extidp', $authUser)));
        $data['email'] = 'new@example.com';
        $this->assertEquals([], $creation->checkData($data, 'extidp', $authUser));
    }

    public function testCreateAccount()
    {
        $creation = new AccountCreation();
        $authUser = $this->getAuthUser();
        $account = $creation->createAccount([
            'username' => 'create_test_other',
            'firstname' => '',
            'lastname' => '',
            'displayname' => 'Johnny',
            // should be ignored
            'email' => 'victim@example.com',
            'status' => Manager::STATUS_DISABLED,
        ], 'extidp', $authUser);

        $account = (new Manager())->getAccountById($account->getAccountId());
        $this->assertEquals('create_test_other', $account->getUserName());
        $this->assertEquals('Johnny', $account->getDisplayName());
        $this->assertEquals('', $account->getData('lastname'));
        $this->assertEquals('create_test_user@example.com', $account->getEmail());
        $this->assertEquals(Manager::STATUS_VALID, $account->getData('status'));

        // next login: the account is found
        $authUser = $this->getAuthUser();
        $adapter = new AccountWorkflowAdapterForWorkflow();
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND,
            $adapter->searchAccount(new WorkflowState($authUser, 'extidp')));
        $this->assertEquals($account->getAccountId(), $authUser->getAccount()->getAccountId());

        // the same idp user cannot have a second account
        $this->expectException(AccountCreationException::class);
        $creation->createAccount(['username' => 'create_test_user'], 'extidp', $authUser);
    }

    public function testCreateAccountWithUsedUsername()
    {
        $this->createOtherAccount();
        $this->assertNull((new AccountCreation())->createAccount(['username' => 'create_test_other'], 'extidp', $this->getAuthUser()));
        $this->assertEmpty((new Manager())->getIdpLink('extidp', 'create-1'));
    }

    public function testAccountIsNotCreatedWhenLinkFails()
    {
        $manager = new class extends Manager {
            public function attachAccountToIdp($accountId, $idpId, $authUserId, $authUserEmail, $idpData = [], $firstUse = false)
            {
                throw new \Exception('link failed');
            }
        };
        try {
            (new AccountCreation($manager))->createAccount(['username' => 'create_test_user'], 'extidp', $this->getAuthUser());
            $this->fail('exception expected');
        }
        catch (\Exception $e) {
            $this->assertEquals('link failed', $e->getMessage());
        }
        $this->assertNull($manager->getAccount('create_test_user'));
    }

    public function testGivenEmailIsKeptAtNextLogin()
    {
        $authUser = $this->getAuthUser('');
        $account = (new AccountCreation())->createAccount(
            ['username' => 'create_test_user', 'email' => 'given@example.com'], 'extidp', $authUser);
        $this->assertEquals('given@example.com', $account->getEmail());

        $authUser->setAccount($account);
        $account = (new Manager())->updateAccountFromAuthUser($authUser);
        $this->assertEquals('given@example.com', $account->getEmail());
    }

    public function testUsernameHavingRightsIsRefused()
    {
        $dao = jDao::get('jacl2db~jacl2usergroup', 'jacl2_profile');
        $record = jDao::createRecord('jacl2db~jacl2usergroup', 'jacl2_profile');
        $record->login = 'create_test_user';
        $record->id_aclgrp = 'admins';
        $dao->insert($record);
        try {
            $creation = new AccountCreation();
            $data = ['username' => 'create_test_user'];
            // even if it is the login given by the idp
            $this->assertEquals(['username'], array_keys($creation->checkData($data, 'extidp', $this->getAuthUser())));
            $this->assertEquals(['username'], array_keys($creation->checkData($data, 'fakextidp', $this->getAuthUser())));
            // logins of loginpass are the usernames of accounts
            $this->assertEquals([], $creation->checkData($data, 'loginpass', $this->getAuthUser()));
            // but another user cannot take it
            $other = new AuthUser('create-2', array(IdentityAttributes::UserName => 'create_test_other',
                IdentityAttributes::Email => 'create_test_other@example.com'));
            $this->assertEquals(['username'], array_keys($creation->checkData($data, 'extidp', $other)));
        }
        finally {
            $dao->deleteByUser('create_test_user');
        }
    }

    public function testUsernameOfLoginpassCannotBeChanged()
    {
        $creation = new AccountCreation();
        $authUser = $this->getAuthUser();
        $this->assertTrue($creation->isUsernameEditable('extidp', $authUser));
        $this->assertFalse($creation->isUsernameEditable('loginpass', $authUser));

        // the username is not needed, and is ignored if it is given
        $this->assertEquals([], $creation->checkData([], 'loginpass', $authUser));
        $account = $creation->createAccount(['username' => 'create_test_other'], 'loginpass', $authUser);
        $this->assertEquals('create_test_user', $account->getUserName());

        // the username is already used: the user should be able to choose another one
        $this->assertTrue($creation->isUsernameEditable('loginpass', $authUser));
    }

    public function testRightsUseTheUsernameOfTheAccount()
    {
        $session = jAuthentication::session();
        $authUser = $this->getAuthUser();
        $adapter = new Acl2Adapter();
        $session->setSessionUser($authUser, new AuthManagerForTest([]));
        try {
            $this->assertEquals('create_test_user', $adapter->getCurrentUserLogin());
            $authUser->setAccount(new AccountForTest('1', 'create_test_other', 'Other', 'create_test_other@example.com'));
            $session->setSessionUser($authUser, new AuthManagerForTest([]));
            $this->assertEquals('create_test_other', $adapter->getCurrentUserLogin());
        }
        finally {
            $session->unsetSessionUser();
        }
    }
}
