<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;
use App\Models\Sale;
use App\Models\Item;
use Config\Services;

class ReturnScenarioTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace    = null;

    protected $giftcardModel;
    protected $saleModel;
    protected $itemModel;
    protected $session;
    protected $giftcardNumber;
    protected $initialGiftcardValue = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        $this->giftcardModel = model(Giftcard::class);
        $this->saleModel = model(Sale::class);
        $this->itemModel = model(Item::class);

        $this->session = Services::session();
        $this->session->destroy();
        $this->session->start();
        Services::injectMock('session', $this->session);

        $this->giftcardNumber = 'TESTGC003';
        $this->createTestGiftcard();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->session) {
            $this->session->destroy();
        }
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

    public function testSaleLibTokenPreventsDuplicateSubmission(): void
    {
        $saleLib = new \App\Libraries\Sale_lib();

        $saleLib->generate_submit_token();

        $firstValidation = $saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $secondValidation = $saleLib->validate_and_mark_token_used();
        $this->assertFalse($secondValidation);
    }

    public function testSaleLibNewTokenAfterClearAll(): void
    {
        $saleLib = new \App\Libraries\Sale_lib();

        $saleLib->generate_submit_token();

        $firstValidation = $saleLib->validate_and_mark_token_used();
        $this->assertTrue($firstValidation);

        $saleLib->clear_all();

        $saleLib->generate_submit_token();

        $secondValidation = $saleLib->validate_and_mark_token_used();
        $this->assertTrue($secondValidation);
    }

    public function testSaleLibAcquireLockPreventsConcurrentProcessing(): void
    {
        $saleLib = new \App\Libraries\Sale_lib();

        $firstLock = $saleLib->acquire_processing_lock();
        $this->assertTrue($firstLock);

        $secondLock = $saleLib->acquire_processing_lock();
        $this->assertFalse($secondLock);
    }

    public function testSaleLibReleaseLockAllowsNewProcessing(): void
    {
        $saleLib = new \App\Libraries\Sale_lib();

        $firstLock = $saleLib->acquire_processing_lock();
        $this->assertTrue($firstLock);

        $saleLib->release_processing_lock();

        $secondLock = $saleLib->acquire_processing_lock();
        $this->assertTrue($secondLock);
    }
}
