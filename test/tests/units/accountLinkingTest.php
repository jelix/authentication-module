<?php

use Jelix\Authentication\Account\AccountLinking;
use Jelix\Authentication\Account\AccountLinkingException;
use Jelix\Authentication\Account\Manager;
use Jelix\Authentication\Core\AuthSession\AuthUser;
use Jelix\Authentication\Core\IdentityAttributes;
use Jelix\Authentication\RequestConfirmation\RequestException;
use Jelix\Authentication\RequestConfirmation\Requests;
use Jelix\Authentication\RequestConfirmation\UserRequest;
use PHPUnit\Framework\TestCase;

class accountLinkingTest extends TestCase
{
    protected $savedAccountsConfig;

    protected $savedLinkingConfig;

    public function setUp(): void
    {
        $config = jApp::config();
        $this->savedAccountsConfig = $config->accounts ?? null;
        $this->savedLinkingConfig = $config->{'accounts:linking'} ?? null;
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        $config = jApp::config();
        $config->accounts = $this->savedAccountsConfig;
        $config->{'accounts:linking'} = $this->savedLinkingConfig;

        $manager = new Manager();
        $account = $manager->getAccount('link_test_user');
        if ($account) {
            jDb::getConnection()->exec('DELETE FROM account_idp WHERE account_id = '.intval($account->getAccountId()));
            $manager->deleteAccount($account->getAccountId());
        }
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
            json_encode(['accountId' => $account->getAccountId(), 'idpId' => $idpId, 'idpUserId' => $idpUserId])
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
}
