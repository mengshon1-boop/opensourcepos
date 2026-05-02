<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;
use App\Models\Sale;
use App\Models\Item;
use Config\Services;

class SaveValueRollbackTest extends CIUnitTestCase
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

        $this->giftcardNumber = 'TESTGC002';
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

    public function testDebitGiftcardAndRollbackRestoresBalance(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($success);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testCreditGiftcardAndRollbackDoesNotChangeBalance(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($success);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testMultipleDebitsAndRollback(): void
    {
        $this->db->transStart();

        $firstSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($firstSuccess);

        $secondSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($secondSuccess);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testDebitThenCreditAndRollback(): void
    {
        $this->db->transStart();

        $debitSuccess = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($debitSuccess);

        $creditSuccess = $this->giftcardModel->credit_giftcard($this->giftcardNumber, 25.00);
        $this->assertTrue($creditSuccess);

        $this->db->transRollback();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testForUpdateLocksRowDuringTransaction(): void
    {
        $this->db->transStart();

        $builder = $this->db->table('giftcards');
        $builder->select('value');
        $builder->where('giftcard_number', $this->giftcardNumber);
        $builder->where('deleted', 0);
        $builder->limit(1);
        $builder->forUpdate();
        $query = $builder->get();
        $giftcard = $query->getRow();

        $this->assertNotNull($giftcard);
        $this->assertEquals($this->initialGiftcardValue, $giftcard->value);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());
    }

    public function testGiftcardValueIsUpdatedWithinTransaction(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 30.00);
        $this->assertTrue($success);

        $builder = $this->db->table('giftcards');
        $builder->select('value');
        $builder->where('giftcard_number', $this->giftcardNumber);
        $builder->where('deleted', 0);
        $builder->limit(1);
        $query = $builder->get();
        $giftcard = $query->getRow();

        $this->assertEquals(70.00, $giftcard->value);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $finalValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(70.00, $finalValue);
    }

    public function testTransactionRollbackAfterGiftcardDebit(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);
        $this->assertTrue($success);

        $builder = $this->db->table('giftcards');
        $builder->select('value');
        $builder->where('giftcard_number', $this->giftcardNumber);
        $builder->where('deleted', 0);
        $builder->limit(1);
        $query = $builder->get();
        $giftcard = $query->getRow();
        $this->assertEquals(50.00, $giftcard->value);

        $this->db->transRollback();

        $finalValue = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $finalValue);
    }

    public function testDebitWithAllowNegativeFlag(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 150.00, true);
        $this->assertTrue($success);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals(-50.00, $giftcard);
    }

    public function testDebitWithoutAllowNegativeFlagExceedsBalance(): void
    {
        $this->db->transStart();

        $success = $this->giftcardModel->debit_giftcard($this->giftcardNumber, 150.00, false);
        $this->assertFalse($success);

        $this->db->transComplete();

        $giftcard = $this->giftcardModel->get_giftcard_value($this->giftcardNumber);
        $this->assertEquals($this->initialGiftcardValue, $giftcard);
    }

    public function testTransStatusReturnsFalseAfterRollback(): void
    {
        $this->db->transStart();

        $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);

        $this->db->transRollback();

        $this->assertFalse($this->db->transStatus());
    }

    public function testTransStatusReturnsTrueAfterSuccessfulCommit(): void
    {
        $this->db->transStart();

        $this->giftcardModel->debit_giftcard($this->giftcardNumber, 50.00);

        $this->db->transComplete();

        $this->assertTrue($this->db->transStatus());
    }
}
