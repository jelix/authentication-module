<?php

use Jelix\Authentication\Account\AccountLinking;
use Jelix\Authentication\Account\AccountLinkingException;
use Jelix\Authentication\Account\AccountWorkflowAdapterForWorkflow;
use Jelix\Authentication\Account\Manager;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityAttributes;
use Jelix\Authentication\Core\Workflow\AccountWorkflowAdapterInterface;
use Jelix\Authentication\Core\Workflow\Step\StepException;
use Jelix\Authentication\Core\Workflow\WorkflowState;
use Jelix\Authentication\RequestConfirmation\RequestException;
use Jelix\Authentication\RequestConfirmation\Requests;
use Jelix\Authentication\RequestConfirmation\UserRequest;
use PHPUnit\Framework\TestCase;

class accountLinkingTest extends TestCase
{
    protected $savedAccountsConfig;

    protected $savedLinkingConfig;

    protected $savedSearchConfig;

    public function setUp(): void
    {
        $config = jApp::config();
        $this->savedAccountsConfig = $config->accounts ?? null;
        $this->savedLinkingConfig = $config->{'accounts:linking'} ?? null;
        $this->savedSearchConfig = $config->{'accounts:search'} ?? null;
        $_SESSION = [];
        // jUrl needs a coordinator
        jApp::saveContext();
        jApp::setCoord(new jCoordinator('', false));
    }

    public function tearDown(): void
    {
        jApp::restoreContext();
        $config = jApp::config();
        $config->accounts = $this->savedAccountsConfig;
        $config->{'accounts:linking'} = $this->savedLinkingConfig;
        $config->{'accounts:search'} = $this->savedSearchConfig;

        $manager = new Manager();
        foreach (['link_test_user', 'link_test_user2'] as $username) {
            $account = $manager->getAccount($username);
            if ($account) {
                jDb::getConnection()->exec('DELETE FROM account_idp WHERE account_id = '.intval($account->getAccountId()));
                $manager->deleteAccount($account->getAccountId());
            }
        }
    }

    protected function setSearchConfig($global, $perIdp)
    {
        $config = jApp::config();
        $accounts = is_array($config->accounts ?? null) ? $config->accounts : [];
        if ($global === null) {
            unset($accounts['accountSearchOnLogin']);
        }
        else {
            $accounts['accountSearchOnLogin'] = $global;
        }
        $config->accounts = $accounts;
        $config->{'accounts:search'} = $perIdp;
    }

    protected function setLinkingConfig($global, $perIdp)
    {
        $config = jApp::config();
        $accounts = is_array($config->accounts ?? null) ? $config->accounts : [];
        if ($global === null) {
            unset($accounts['accountLinkingOnLogin']);
        }
        else {
            $accounts['accountLinkingOnLogin'] = $global;
        }
        $config->accounts = $accounts;
        $config->{'accounts:linking'} = $perIdp;
    }

    public function testLinkingMode()
    {
        $linking = new AccountLinking();

        $this->setLinkingConfig(null, null);
        $this->assertEquals(AccountLinking::MODE_EMAIL, $linking->getLinkingMode('foo'));

        $this->setLinkingConfig('auto', null);
        $this->assertEquals(AccountLinking::MODE_AUTO, $linking->getLinkingMode('foo'));

        // "off" and "on" are read as booleans from ini files
        $this->setLinkingConfig(false, null);
        $this->assertEquals(AccountLinking::MODE_OFF, $linking->getLinkingMode('foo'));
        $this->setLinkingConfig(true, null);
        $this->assertEquals(AccountLinking::MODE_AUTO, $linking->getLinkingMode('foo'));

        $this->setLinkingConfig('email', ['foo' => 'auto', 'bar' => false]);
        $this->assertEquals(AccountLinking::MODE_AUTO, $linking->getLinkingMode('foo'));
        $this->assertEquals(AccountLinking::MODE_OFF, $linking->getLinkingMode('bar'));
        $this->assertEquals(AccountLinking::MODE_EMAIL, $linking->getLinkingMode('baz'));

        $this->setLinkingConfig('bad value', null);
        $this->assertEquals(AccountLinking::MODE_OFF, $linking->getLinkingMode('foo'));
    }

    public function testMaskEmail()
    {
        $this->assertEquals('j*******@example.com', AccountLinking::maskEmail('john.doe@example.com'));
        $this->assertEquals('j*@example.com', AccountLinking::maskEmail('j@example.com'));
        $this->assertEquals('****', AccountLinking::maskEmail('john'));
    }

    protected function createAccount()
    {
        $manager = new Manager();
        $account = $manager->getAccount('link_test_user');
        if ($account) {
            jDb::getConnection()->exec('DELETE FROM account_idp WHERE account_id = '.intval($account->getAccountId()));
            $manager->deleteAccount($account->getAccountId());
        }
        $record = $manager->createAccountRecordObject('link_test_user', 'link_test_user@example.com');
        $manager->saveNewAccount($record);
        return $manager->getAccount('link_test_user');
    }

    protected function createRequest($account, $idpId, $idpUserId)
    {
        return (new Requests())->createRequest(
            UserRequest::TYPE_ACCOUNT_LINK,
            $account->getUserName(),
            $account->getEmail(),
            new \DateInterval('PT5M'),
            json_encode(['accountId' => $account->getAccountId(), 'idpId' => $idpId, 'idpUserId' => $idpUserId]),
            AccountLinking::MAX_ATTEMPTS
        );
    }

    public function testConfirmLinking()
    {
        $account = $this->createAccount();
        $authUser = new AuthUser('ext-42', array(
            IdentityAttributes::UserName => 'link_test_user',
            IdentityAttributes::Email => 'other@example.com',
        ));
        $request = $this->createRequest($account, 'extidp', 'ext-42');
        $linking = new AccountLinking();

        // request of another user
        try {
            $linking->confirmLinking($request->getRequestId(), $request->getReadableRequestCode(), 'otheridp', $authUser);
            $this->fail('A request of another idp should not be accepted');
        }
        catch (RequestException $e) {
            $this->assertEquals(RequestException::CODE_EXPIRED_CODE, $e->getCode());
        }

        // bad code
        try {
            $linking->confirmLinking($request->getRequestId(), 'badcode', 'extidp', $authUser);
            $this->fail('A bad code should not be accepted');
        }
        catch (RequestException $e) {
            $this->assertEquals(RequestException::CODE_BAD_CONFIRMATION_CODE, $e->getCode());
        }
        $this->assertNull($authUser->getAccount());

        // good code
        $linkedAccount = $linking->confirmLinking($request->getRequestId(), $request->getReadableRequestCode(), 'extidp', $authUser);
        $this->assertEquals($account->getAccountId(), $linkedAccount->getAccountId());
        $this->assertSame($linkedAccount, $authUser->getAccount());

        $manager = new Manager();
        $found = $manager->searchAccountByIdp('extidp', 'ext-42');
        $this->assertNotNull($found);
        $this->assertEquals($account->getAccountId(), $found->getAccountId());
        $this->assertEquals('other@example.com', $manager->getIdpLink('extidp', 'ext-42')->idp_user_email);

        // the request cannot be used twice
        $this->expectException(RequestException::class);
        $linking->confirmLinking($request->getRequestId(), $request->getReadableRequestCode(), 'extidp', $authUser);
    }

    public function testTooManyAttempts()
    {
        $account = $this->createAccount();
        $authUser = new AuthUser('ext-43', array(
            IdentityAttributes::UserName => 'link_test_user',
        ));
        $request = $this->createRequest($account, 'extidp', 'ext-43');
        $linking = new AccountLinking();

        for ($i = 1; $i < AccountLinking::MAX_ATTEMPTS; $i++) {
            // the number of attempts does not depend on the session
            //$_SESSION = [];
            try {
                $linking->confirmLinking($request->getRequestId(), 'badcode', 'extidp', $authUser);
                $this->fail('A bad code should not be accepted');
            }
            catch (RequestException $e) {
                $this->assertEquals(RequestException::CODE_BAD_CONFIRMATION_CODE, $e->getCode());
            }
        }

        try {
            $linking->confirmLinking($request->getRequestId(), 'badcode', 'extidp', $authUser);
            $this->fail('Too many attempts should be detected');
        }
        catch (AccountLinkingException $e) {
        }

        // the request is cancelled: even the good code is refused
        try {
            $linking->confirmLinking($request->getRequestId(), $request->getReadableRequestCode(), 'extidp', $authUser);
            $this->fail('A cancelled request should not be accepted');
        }
        catch (RequestException $e) {
            $this->assertEquals(RequestException::CODE_EXPIRED_CODE, $e->getCode());
        }
        $this->assertNull((new Manager())->searchAccountByIdp('extidp', 'ext-43'));
    }

    public function testSearchMode()
    {
        $linking = new AccountLinking();

        $this->setSearchConfig(null, null);
        $this->assertEquals(AccountLinking::SEARCH_EMAIL, $linking->getSearchMode('foo'));
        // the value given by the idp
        $this->assertEquals(AccountLinking::SEARCH_USERNAME, $linking->getSearchMode('foo', 'username'));

        $this->setSearchConfig('username', null);
        $this->assertEquals(AccountLinking::SEARCH_USERNAME, $linking->getSearchMode('foo'));
        // the value given by the idp has priority over the global configuration
        $this->assertEquals(AccountLinking::SEARCH_EMAIL, $linking->getSearchMode('foo', 'email'));

        // "off" is read as a boolean from ini files
        $this->setSearchConfig(false, null);
        $this->assertEquals(AccountLinking::SEARCH_OFF, $linking->getSearchMode('foo'));

        // the configuration for an idp has priority over the value given by the idp
        $this->setSearchConfig('username', ['foo' => 'email', 'bar' => false]);
        $this->assertEquals(AccountLinking::SEARCH_EMAIL, $linking->getSearchMode('foo', 'username'));
        $this->assertEquals(AccountLinking::SEARCH_OFF, $linking->getSearchMode('bar', 'username'));
        $this->assertEquals(AccountLinking::SEARCH_USERNAME, $linking->getSearchMode('baz'));

        $this->setSearchConfig('bad value', null);
        $this->assertEquals(AccountLinking::SEARCH_OFF, $linking->getSearchMode('foo'));
    }

    public function testGetAccountsByEmail()
    {
        $account = $this->createAccount();
        $manager = new Manager();

        $accounts = $manager->getAccountsByEmail(' Link_Test_User@EXAMPLE.com ');
        $this->assertCount(1, $accounts);
        $this->assertEquals($account->getAccountId(), $accounts[0]->getAccountId());

        $this->assertCount(0, $manager->getAccountsByEmail('unknown@example.com'));
        $this->assertCount(0, $manager->getAccountsByEmail(''));

        $authUser = new AuthUser('ext-44', array(
            IdentityAttributes::UserName => 'someone',
            IdentityAttributes::Email => 'link_test_user@example.com',
        ));
        $accounts = $manager->getAccountsFromAuthUserEmail($authUser);
        $this->assertCount(1, $accounts);
        $this->assertEquals($account->getAccountId(), $accounts[0]->getAccountId());
    }

    protected function searchAccount(AuthUser $authUser, array $features = [])
    {
        $state = new WorkflowState($authUser, 'extidp', $features);
        $adapter = new AccountWorkflowAdapterForWorkflow();
        return $adapter->searchAccount($state);
    }

    public function testSearchAccountByEmail()
    {
        $account = $this->createAccount();
        $this->setLinkingConfig('email', null);
        $this->setSearchConfig(null, null);
        $config = jApp::config();
        $config->accounts['autoCreateAccountOnLogin'] = false;

        // same email, other username: found by email
        $authUser = new AuthUser('ext-45', array(
            IdentityAttributes::UserName => 'someone',
            IdentityAttributes::Email => 'LINK_TEST_USER@example.com',
        ));
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK, $this->searchAccount($authUser));

        // same username, other email: not found, except if the idp asks a search by username
        $authUser = new AuthUser('ext-46', array(
            IdentityAttributes::UserName => 'link_test_user',
            IdentityAttributes::Email => 'other@example.com',
        ));
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND, $this->searchAccount($authUser));
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK,
            $this->searchAccount($authUser, [AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_ACCOUNT_SEARCH => 'username']));

        // no search
        $this->setSearchConfig(null, ['extidp' => false]);
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_NOT_FOUND,
            $this->searchAccount($authUser, [AccountWorkflowAdapterInterface::WORKFLOW_FEATURE_ACCOUNT_SEARCH => 'username']));
    }

    public function testSearchAccountByEmailAutoLinking()
    {
        $account = $this->createAccount();
        $this->setLinkingConfig('auto', null);
        $this->setSearchConfig(null, null);

        // the email is not verified by the idp: the link should be confirmed
        $authUser = new AuthUser('ext-47', array(
            IdentityAttributes::UserName => 'someone',
            IdentityAttributes::Email => 'link_test_user@example.com',
        ));
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK, $this->searchAccount($authUser));
        $this->assertNull($authUser->getAccount());

        // the email is verified: the account is linked
        $authUser->setAttribute(IdentityAttributes::EmailVerified, true);
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_FOUND, $this->searchAccount($authUser));
        $this->assertEquals($account->getAccountId(), $authUser->getAccount()->getAccountId());
        $this->assertNotNull((new Manager())->searchAccountByIdp('extidp', 'ext-47'));
    }

    public function testSearchAccountWithAmbiguousEmail()
    {
        $this->createAccount();
        $manager = new Manager();
        $record = $manager->createAccountRecordObject('link_test_user2', 'Link_Test_User@example.com');
        $manager->saveNewAccount($record);
        $this->setLinkingConfig('email', null);
        $this->setSearchConfig(null, null);

        $authUser = new AuthUser('ext-48', array(
            IdentityAttributes::UserName => 'someone',
            IdentityAttributes::Email => 'link_test_user@example.com',
        ));
        $this->expectException(StepException::class);
        $this->searchAccount($authUser);
    }

    public function testActionToLinkAccountFoundByEmail()
    {
        $account = $this->createAccount();
        // another account has the username given by the idp
        $manager = new Manager();
        $manager->saveNewAccount($manager->createAccountRecordObject('link_test_user2', 'other2@example.com'));
        $this->setLinkingConfig('email', null);
        $this->setSearchConfig(null, null);

        $authUser = new AuthUser('ext-49', array(
            IdentityAttributes::UserName => 'link_test_user2',
            IdentityAttributes::Email => 'link_test_user@example.com',
        ));
        $state = new WorkflowState($authUser, 'extidp');
        $adapter = new AccountWorkflowAdapterForWorkflow();
        $this->assertEquals(AccountWorkflowAdapterInterface::SEARCH_RESULT_ACCOUNT_TO_LINK, $adapter->searchAccount($state));

        $action = $adapter->getActionToLinkAccount($state);
        parse_str(parse_url($action->getUrl(), PHP_URL_QUERY), $params);
        $request = (new AccountLinking())->getPendingRequest($params['request_id'], 'extidp', $authUser);
        $this->assertNotNull($request);
        $this->assertEquals($account->getUserName(), $request->getLogin());
        $this->assertEquals('link_test_user@example.com', $request->getEmail());
    }
}
