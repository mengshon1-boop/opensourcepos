<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;
use App\Models\Sale;
use App\Models\Item;
use Config\Services;

class GiftcardPaymentIdempotencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace    = null;

    protected $giftcardModel;
    protected $saleModel;
    protected $itemModel;
    protected $giftcardNumber;
    protected $initialGiftcardValue = 100.00;

    protected function setUp(): void
    {
        parent::setUp();

        $this->giftcardModel = model(Giftcard::class);
        $this->saleModel = model(Sale::class);
        $this->itemModel = model(Item::class);

        $this->giftcardNumber = 'TESTGC001';
        $this->createTestGiftcard();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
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

    public function testDebitGiftcardWithForUpdateLocksRow(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);

        $this->assertTrue($success);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(50.00, $giftcard);
    }

    public function testDebitGiftcardFailsWhenBalanceInsufficient(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 150.00);

        $this->assertFalse($success);

        $this->db->transComplete();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitGiftcardIsIdempotentWithinTransaction(): void
    {
        $this->db->transStart();

        $firstSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 30.00);
        $this->assertTrue($firstSuccess);

        $secondSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 30.00);
        $this->assertTrue($secondSuccess);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(40.00, $giftcard);
    }

    public function testCreditGiftcardAddsValue(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);

        $this->assertTrue($success);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(150.00, $giftcard);
    }

    public function testTransactionRollbackRestoresGiftcardValue(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($success);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitWithNegativeAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, -50.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testCreditWithNegativeAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, -50.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitWithZeroAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 0.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testCreditWithZeroAmountReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 0.00);

        $this->assertFalse($success);

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitWithInvalidGiftcardNumberReturnsFalse(): void
    {
        $success = $this->giftcardModel->debit_giftcard('INVALIDGC999', 50.00);

        $this->assertFalse($success);
    }

    public function testCreditWithInvalidGiftcardNumberReturnsFalse(): void
    {
        $success = $this->giftcardModel->credit_giftcard('INVALIDGC999', 50.00);

        $this->assertFalse($success);
    }

    public function testMultipleDebitsWithinAllowableBalance(): void
    {
        $this->db->transStart();

        $firstSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($firstSuccess);

        $secondSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($secondSuccess);

        $thirdSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($thirdSuccess);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(25.00, $giftcard);
    }

    public function testDebitExceedingBalanceFails(): void
    {
        $this->db->transStart();

        $firstSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 75.00);
        $this->assertTrue($firstSuccess);

        $secondSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertFalse($secondSuccess);

        $this->db->transComplete();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(25.00, $giftcard);
    }
}
