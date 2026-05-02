<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Giftcard;

class GiftcardTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace    = null;

    protected Giftcard $giftcardModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giftcardModel = model(Giftcard::class);
    }

    private function createGiftcard(string $number, float $value): int
    {
        $giftcardData = [
            'giftcard_number' => $number,
            'value' => $value,
            'deleted' => 0,
            'record_time' => date('Y-m-d H:i:s'),
        ];

        $this->giftcardModel->save_value($giftcardData);
        return $giftcardData['giftcard_id'];
    }

    public function testDebitGiftcardSuccessfullyDeductsBalance(): void
    {
        $giftcardNumber = '1001';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, 30.00);

        $this->assertTrue($result);
        $newValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(70.00, $newValue);
    }

    public function testDebitGiftcardFailsWhenInsufficientBalance(): void
    {
        $giftcardNumber = '1002';
        $this->createGiftcard($giftcardNumber, 50.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, 100.00);

        $this->assertFalse($result);
        $remainingValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(50.00, $remainingValue);
    }

    public function testDebitGiftcardFailsWithZeroAmount(): void
    {
        $giftcardNumber = '1003';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, 0.00);

        $this->assertFalse($result);
    }

    public function testDebitGiftcardFailsWithNegativeAmount(): void
    {
        $giftcardNumber = '1004';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, -50.00);

        $this->assertFalse($result);
    }

    public function testDebitGiftcardFailsForNonExistentCard(): void
    {
        $result = $this->giftcardModel->debit_giftcard('999999', 50.00);

        $this->assertFalse($result);
    }

    public function testCreditGiftcardSuccessfullyAddsBalance(): void
    {
        $giftcardNumber = '1005';
        $this->createGiftcard($giftcardNumber, 50.00);

        $result = $this->giftcardModel->credit_giftcard($giftcardNumber, 30.00);

        $this->assertTrue($result);
        $newValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(80.00, $newValue);
    }

    public function testCreditGiftcardFailsWithZeroAmount(): void
    {
        $giftcardNumber = '1006';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result = $this->giftcardModel->credit_giftcard($giftcardNumber, 0.00);

        $this->assertFalse($result);
    }

    public function testCreditGiftcardFailsWithNegativeAmount(): void
    {
        $giftcardNumber = '1007';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result = $this->giftcardModel->credit_giftcard($giftcardNumber, -30.00);

        $this->assertFalse($result);
    }

    public function testCreditGiftcardFailsForNonExistentCard(): void
    {
        $result = $this->giftcardModel->credit_giftcard('999999', 50.00);

        $this->assertFalse($result);
    }

    public function testDebitGiftcardAllowsNegativeWhenAllowNegativeIsTrue(): void
    {
        $giftcardNumber = '1008';
        $this->createGiftcard($giftcardNumber, 50.00);

        $result = $this->giftcardModel->debit_giftcard($giftcardNumber, 100.00, true);

        $this->assertTrue($result);
        $newValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(-50.00, $newValue);
    }

    public function testMultipleDebitsWorkCorrectly(): void
    {
        $giftcardNumber = '1009';
        $this->createGiftcard($giftcardNumber, 100.00);

        $result1 = $this->giftcardModel->debit_giftcard($giftcardNumber, 30.00);
        $result2 = $this->giftcardModel->debit_giftcard($giftcardNumber, 40.00);

        $this->assertTrue($result1);
        $this->assertTrue($result2);
        $remainingValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(30.00, $remainingValue);
    }

    public function testDebitThenCreditWorksCorrectly(): void
    {
        $giftcardNumber = '1010';
        $this->createGiftcard($giftcardNumber, 100.00);

        $debitResult = $this->giftcardModel->debit_giftcard($giftcardNumber, 40.00);
        $creditResult = $this->giftcardModel->credit_giftcard($giftcardNumber, 20.00);

        $this->assertTrue($debitResult);
        $this->assertTrue($creditResult);
        $finalValue = $this->giftcardModel->get_giftcard_value($giftcardNumber);
        $this->assertEquals(80.00, $finalValue);
    }
}
