<?php

use Jelix\Authentication\RequestConfirmation\RequestException;
use Jelix\Authentication\RequestConfirmation\UserRequest;
use PHPUnit\Framework\TestCase;
use Jelix\Authentication\RequestConfirmation\Requests;

class confirmationRequestTest extends TestCase
{

    protected static $reqId;
    protected static $reqCode;
    protected static $reqId2;

    public function testCreateConfirmationRequest()
    {
        \jDb::getConnection()->exec('DELETE FROM auth_user_requests');
        $requests = new Requests();
        $ttl =  new \DateInterval('PT5M');
        $userReq = $requests->createRequest(
            UserRequest::TYPE_RECOVERY_ACCOUNT,
            'robert',
            'robert@example.com',
            $ttl);
        self::$reqId = $userReq->getRequestId();
        self::$reqCode = $userReq->getReadableRequestCode();
        $this->assertNotEmpty($userReq->getRequestId());
        $this->assertNotEmpty($userReq->getHashedRequestCode());
        $this->assertEquals('robert', $userReq->getLogin());
        $this->assertEquals('robert@example.com', $userReq->getEmail());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_PENDING));

    }

    /**
     * @depends testCreateConfirmationRequest
     */
    public function testCreateFakeConfirmationRequest()
    {
        $requests = new Requests();
        $userReq = $requests->createFakeRequest(UserRequest::TYPE_RECOVERY_ACCOUNT);
        self::$reqId2 = $userReq->getRequestId();
        $this->assertNotEmpty($userReq->getRequestId());
        // the code is hashed like a real one, but it is not given
        $this->assertNotEmpty($userReq->getHashedRequestCode());
        $this->assertNull($userReq->getReadableRequestCode());
        $this->assertEquals('', $userReq->getLogin());
        $this->assertEquals('', $userReq->getEmail());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_FAKE));

    }

    /**
     * @depends testCreateFakeConfirmationRequest
     */
    public function testGetConfirmationRequest()
    {
        $requests = new Requests();
        $userReq = $requests->getRequest(self::$reqId);
        $this->assertNotNull($userReq);
        $this->assertEquals(self::$reqId, $userReq->getRequestId());
        $this->assertNull($userReq->getReadableRequestCode());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_PENDING));

        $userReq = $requests->getRequest(self::$reqId2);
        $this->assertNotNull($userReq);
        $this->assertEquals(self::$reqId2, $userReq->getRequestId());
        $this->assertNull($userReq->getReadableRequestCode());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_FAKE));
    }

    /**
     * @depends testGetConfirmationRequest
     */
    public function testCheckGoodCode()
    {
        $requests = new Requests();
        $userReq = $requests->checkRequest(self::$reqId, self::$reqCode);
        $this->assertNotNull($userReq);
        $this->assertEquals(self::$reqId, $userReq->getRequestId());
    }

    /**
     * @depends testCheckGoodCode
     */
    public function testCheckBadCode()
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionCode(RequestException::CODE_BAD_CONFIRMATION_CODE);
        $requests = new Requests();
        $requests->checkRequest(self::$reqId, '1234');
    }

    /**
     * @depends testCheckBadCode
     */
    public function testCheckCodeBadReqId()
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionCode(RequestException::CODE_BAD_CONFIRMATION_CODE);
        $requests = new Requests();
        $requests->checkRequest('1324654987987', self::$reqCode);
    }

    /**
     * @depends testCheckCodeBadReqId
     */
    public function testCheckExpiredCode()
    {
        $db = \jDb::getConnection();
        $db->exec('UPDATE auth_user_requests SET req_expiration_date = \'2023-12-12 12:12\' WHERE req_id = \''.self::$reqId."'");
        $this->expectException(RequestException::class);
        $this->expectExceptionCode(RequestException::CODE_EXPIRED_CODE);
        $requests = new Requests();
        $requests->checkRequest(self::$reqId, self::$reqCode);
    }

    /**
     * @depends testCheckExpiredCode
     */
    public function testCheckCodeBadStatus()
    {
        $db = \jDb::getConnection();
        $db->exec('UPDATE auth_user_requests SET req_status=\''.UserRequest::STATUS_CANCELLED.'\',  req_expiration_date = \''.date('Y-m-d').' 23:59\' WHERE req_id = \''.self::$reqId."'");
        $this->expectException(RequestException::class);
        $this->expectExceptionCode(RequestException::CODE_EXPIRED_CODE);
        $requests = new Requests();
        $requests->checkRequest(self::$reqId, self::$reqCode);
    }


    public function testSaveAsCheckedConfirmed()
    {
        $requests = new Requests();
        $ttl =  new \DateInterval('PT5M');
        $userReq = $requests->createRequest(
            UserRequest::TYPE_RECOVERY_ACCOUNT,
            'alain',
            'alain@example.com',
            $ttl);
        $reqId = $userReq->getRequestId();

        $userReq->saveAsChecked();

        $userReq = $requests->getRequest($reqId);
        $this->assertNotNull($userReq);
        $this->assertEquals($reqId, $userReq->getRequestId());
        $this->assertEquals('alain', $userReq->getLogin());
        $this->assertEquals('alain@example.com', $userReq->getEmail());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_CHECKED));

        $userReq->saveAsConfirmed();

        $userReq = $requests->getRequest($reqId);
        $this->assertNotNull($userReq);
        $this->assertEquals($reqId, $userReq->getRequestId());
        $this->assertTrue($userReq->hasStatus($userReq::STATUS_CONFIRMED));

    }


    protected function checkCodeAndGetError(Requests $requests, $reqId, $code)
    {
        try {
            $requests->checkRequest($reqId, $code);
        }
        catch (RequestException $e) {
            return $e->getCode();
        }
        return 0;
    }

    public function testRemainingAttempts()
    {
        $requests = new Requests();
        $userReq = $requests->createRequest(
            UserRequest::TYPE_RECOVERY_ACCOUNT,
            'bernard',
            'bernard@example.com',
            new \DateInterval('PT5M'),
            null,
            3);
        $reqId = $userReq->getRequestId();
        $code = $userReq->getReadableRequestCode();
        $this->assertEquals(3, $userReq->getRemainingAttempts());

        // a good code does not use an attempt
        $this->assertEquals(0, $this->checkCodeAndGetError($requests, $reqId, $code));
        $this->assertEquals(3, $requests->getRequest($reqId)->getRemainingAttempts());

        // wrong codes use attempts
        $this->assertEquals(RequestException::CODE_BAD_CONFIRMATION_CODE, $this->checkCodeAndGetError($requests, $reqId, 'bad'));
        $this->assertEquals(2, $requests->getRequest($reqId)->getRemainingAttempts());
        $this->assertEquals(RequestException::CODE_BAD_CONFIRMATION_CODE, $this->checkCodeAndGetError($requests, $reqId, 'bad'));
        $this->assertEquals(1, $requests->getRequest($reqId)->getRemainingAttempts());

        // the good code is still accepted
        $this->assertEquals(0, $this->checkCodeAndGetError($requests, $reqId, $code));
        $this->assertEquals(1, $requests->getRequest($reqId)->getRemainingAttempts());

        // last attempt: the request is cancelled
        $this->assertEquals(RequestException::CODE_TOO_MANY_ATTEMPTS, $this->checkCodeAndGetError($requests, $reqId, 'bad'));
        $userReq = $requests->getRequest($reqId);
        $this->assertEquals(0, $userReq->getRemainingAttempts());
        $this->assertTrue($userReq->hasStatus(UserRequest::STATUS_CANCELLED));

        // the good code is not accepted anymore
        $this->assertEquals(RequestException::CODE_TOO_MANY_ATTEMPTS, $this->checkCodeAndGetError($requests, $reqId, $code));
        $this->assertEquals(0, $requests->getRequest($reqId)->getRemainingAttempts());
    }

    public function testFakeRequestBehavesLikeRealRequest()
    {
        $requests = new Requests();
        $ttl = new \DateInterval('PT5M');
        $fakeReq = $requests->createFakeRequest(UserRequest::TYPE_RECOVERY_ACCOUNT, $ttl);
        $realReq = $requests->createRequest(UserRequest::TYPE_RECOVERY_ACCOUNT, 'gilbert', 'gilbert@example.com', $ttl);
        $this->assertEquals(Requests::DEFAULT_MAX_ATTEMPTS, $fakeReq->getRemainingAttempts());

        // same errors for wrong codes, then when there are no more attempts
        for ($i = 1; $i <= Requests::DEFAULT_MAX_ATTEMPTS + 1; $i++) {
            $realError = $this->checkCodeAndGetError($requests, $realReq->getRequestId(), 'bad');
            $fakeError = $this->checkCodeAndGetError($requests, $fakeReq->getRequestId(), 'bad');
            $this->assertEquals($realError, $fakeError, 'attempt '.$i);
            $this->assertEquals(
                ($i < Requests::DEFAULT_MAX_ATTEMPTS ? RequestException::CODE_BAD_CONFIRMATION_CODE : RequestException::CODE_TOO_MANY_ATTEMPTS),
                $fakeError, 'attempt '.$i);
        }
    }

    public function testFakeRequestNeverAcceptsCode()
    {
        $requests = new Requests();
        $fakeReq = $requests->createFakeRequest(UserRequest::TYPE_RECOVERY_ACCOUNT);
        // even with the right code (taken from the database, as nobody knows it)
        $db = \jDb::getConnection();
        $code = '123456';
        $db->exec('UPDATE auth_user_requests SET req_code = '.$db->quote(password_hash($code, PASSWORD_DEFAULT)).
            ' WHERE req_id = '.$db->quote($fakeReq->getRequestId()));
        $this->assertEquals(RequestException::CODE_BAD_CONFIRMATION_CODE,
            $this->checkCodeAndGetError($requests, $fakeReq->getRequestId(), $code));
    }
}
