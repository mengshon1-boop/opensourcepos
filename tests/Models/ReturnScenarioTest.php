<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;
use App\Models\Sale;
use App\Models\Item;
use CodeIgniter\Session\Handlers\ArrayHandler;
use CodeIgniter\Session\Session;
use Config\Services;

class ReturnScenariotest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace    = null;

    protected $giftcardModel;
    protected $saleModel;
    protected $itemModel;
    protected $saleLib;
    protected $session;
    protected $giftcardNumber;
    protected $initialGiftcardValue = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        $this->giftcardModel = model(Giftcard::class);
        $this->saleModel = model(Sale::class);
        $this->itemModel = model(Item::class);

        $this->session = new Session(new ArrayHandler(config('App'), config('App'));
        $this->session->start();
        Services::injectMock('session', $this->session);

        $this->saleLib = new \App\Libraries\Sale_lib();

        $this->giftcardNumber = 'TESTGC003';
        $this->createTestGiftcard();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->session->destroy();
    }

    private function createTestGiftcard(): void
    {
        $giftcardData = [
            'giftcard_number' => $this->giftcardNumber,
            'value' => $this->initialGiftcardValue,
            'deleted' => 0,
            'person_id' => 1,
        ];

        $builder = $this->db->table('giftcards');
        $builder->insert($giftcardData);
    }

    public function testCreditGiftcardIncreasesValue(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);

        $this->assertTrue($success);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $giftcard);
    }

    public function testCreditGiftcardWithNegativeAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, -50.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testCreditGiftcardWithZeroAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 0.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testCreditGiftcardWithInvalidNumberReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard('INVALIDGC999', 50.00);

        $this->assertFalse($success);
    }

    public function testMultipleCreditsWithinSameTransaction(): void
    {
        $this->db->transStart();

        $firstSuccess = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($firstSuccess);

        $secondSuccess = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($secondSuccess);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $giftcard);
    }

    public function testCreditAndRollbackDoesNotChangeValue(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($success);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitThenCreditFullCycle(): void
    {
        $this->db->transStart();

        $debitSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($debitSuccess);

        $creditSuccess = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($creditSuccess);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testSaleLibTokenPreventsDuplicateCredit(): void
    {
        $this->saleLib->generate_submit_token();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertFalse($secondValidation);
    }

    public function testSaleLibNewTokenAfterClearAll(): void
    {
        $this->saleLib->generate_submit_token();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $this->saleLib->clear_all();

        $this->saleLib->generate_submit_token();

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($secondValidation);
    }

    public function testSaleLibAcquireLockPreventsConcurrentProcessing(): void
    {
        $firstLock = $this->saleLib->acquire_processing_lock();
        $this->assertTrue($firstLock);

        $secondLock = $this->saleLib->acquire_processing_lock();
        $this->assertFalse($secondLock);
    }

    public function testSaleLibReleaseLockAllowsNewProcessing(): void
    {
        $firstLock = $this->saleLib->acquire_processing_lock();
        $this->assertTrue($firstLock);

        $this->saleLib->release_processing_lock();

        $secondLock = $this->saleLib->acquire_processing_lock();
        $this->assertTrue($secondLock);
    }

    public function testIdempotencyForReturnScenario(): void
    {
        $this->saleLib->generate_submit_token();
        $this->saleLib->acquire_processing_lock();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $this->db->transStart();
        $creditSuccess = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($creditSuccess);
        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $this->saleLib->clear_all();

        $firstValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $firstValue);

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertFalse($secondValidation);

        $finalValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $finalValue);
    }

    public function testReturnScenarioWithNewToken(): void
    {
        $this->saleLib->generate_submit_token();

        $firstValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $this->db->transStart();
        $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->db->transComplete();

        $firstValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $firstValue);

        $this->saleLib->clear_all();

        $this->saleLib->generate_submit_token();

        $secondValidation = $this->saleLib->validate_and_mark_token_used();
        $this->assertTrue($secondValidation);

        $this->db->transStart();
        $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->db->transComplete();

        $finalValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(200.00, $finalValue);
    }
}
