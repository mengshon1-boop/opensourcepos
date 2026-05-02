<?php

namespace Tests\Libraries;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Session\Session;
use Config\Services;

class Sale_libIdempotencyTest extends CIUnitTestCase
{
    protected $saleLib;
    protected $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = new Session(new ArrayHandler(config('App'), config('App'));
        $this->session->start();
        Services::injectMock('session', $this->session);

        $this->saleLib = new \App\Libraries\Sale_lib();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->session->destroy();
    }

    public function testGenerateSubmitTokenCreatesNewToken(): void
    {
        $token = $this->saleLib->generate_submit_token();

        $this->assertNotNull($token);
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        $storedToken = $this->session->get('sale_submit_token');
        $this->assertEquals($token, $storedToken);

        $isUsed = $this->session->get('sale_submit_token_used');
        $this->assertFalse($isUsed);
    }

    public function testGetSubmitTokenReturnsStoredToken(): void
    {
        $expectedToken = 'test_token_123';
        $this->session->set('sale_submit_token', $expectedToken);

        $token = $this->saleLib->get_submit_token();

        $this->assertEquals($expectedToken, $token);
    }

    public function testGetSubmitTokenReturnsNullWhenNoToken(): void
    {
        $token = $this->saleLib->get_submit_token();

        $this->assertNull($token);
    }

    public function testValidateAndMarkTokenUsedReturnsTrueWhenTokenIsValid(): void
    {
        $this->saleLib->generate_submit_token();

        $result = $this->saleLib->validate_and_mark_token_used();

        $this->assertTrue($result);

        $isUsed = $this->session->get('sale_submit_token_used');
        $this->assertTrue($isUsed);
    }

    public function testValidateAndMarkTokenUsedReturnsFalseWhenNoToken(): void
    {
        $result = $this->saleLib->validate_and_mark_token_used();

        $this->assertFalse($result);
    }

    public function testValidateAndMarkTokenUsedReturnsFalseWhenTokenAlreadyUsed(): void
    {
        $this->saleLib->generate_submit_token();

        $firstResult = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstResult);

        $secondResult = $this->saleLib->validate_and_mark_token_used();
        $this->assertFalse($secondResult);
    }

    public function testClearSubmitTokenRemovesToken(): void
    {
        $this->saleLib->generate_submit_token();

        $this->saleLib->clear_submit_token();

        $token = $this->session->get('sale_submit_token');
        $this->assertNull($token);

        $isUsed = $this->session->get('sale_submit_token_used');
        $this->assertNull($isUsed);
    }

    public function testAcquireProcessingLockReturnsTrueWhenNoLock(): void
    {
        $result = $this->saleLib->acquire_processing_lock();

        $this->assertTrue($result);

        $lockTime = $this->session->get('sale_processing_lock');
        $this->assertNotNull($lockTime);
        $this->assertIsInt($lockTime);
    }

    public function testAcquireProcessingLockReturnsFalseWhenLockExists(): void
    {
        $firstResult = $this->saleLib->acquire_processing_lock();
        $this->assertTrue($firstResult);

        $secondResult = $this->saleLib->acquire_processing_lock();
        $this->assertFalse($secondResult);
    }

    public function testReleaseProcessingLockRemovesLock(): void
    {
        $this->saleLib->acquire_processing_lock();

        $this->saleLib->release_processing_lock();

        $lockTime = $this->session->get('sale_processing_lock');
        $this->assertNull($lockTime);
    }

    public function testAcquireProcessingLockReturnsTrueAfterLockExpires(): void
    {
        $this->session->set('sale_processing_lock', time() - 35);

        $result = $this->saleLib->acquire_processing_lock();

        $this->assertTrue($result);
    }

    public function testGenerateSubmitTokenAfterClearAll(): void
    {
        $firstToken = $this->saleLib->generate_submit_token();
        $this->saleLib->validate_and_mark_token_used();

        $this->saleLib->clear_all();

        $secondToken = $this->saleLib->generate_submit_token();

        $this->assertNotNull($secondToken);
        $this->assertNotEquals($firstToken, $secondToken);

        $result = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($result);
    }

    public function testIdempotencyScenarioDuplicateSubmission(): void
    {
        $this->saleLib->generate_submit_token();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertFalse($secondValidation);
    }

    public function testIdempotencyScenarioNewRequestAfterClear(): void
    {
        $this->saleLib->generate_submit_token();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $this->saleLib->clear_all();

        $this->saleLib->generate_submit_token();

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($secondValidation);
    }
}
