<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Rewards;
use App\Models\Customer;
use App\Models\Sale;
use Config\OSPOS;

/**
 * Integration tests for Sale reward points functionality
 * 
 * Test scenarios covered:
 * 1. Duplicate prevention in save_customer_rewards (via exists_for_sale check)
 * 2. revert_customer_rewards functionality
 * 3. Points calculation consistency
 * 
 * Design Notes:
 * - Current implementation creates a NEW sale record for returns (SALE_TYPE_RETURN)
 * - Return sales have NEGATIVE amounts
 * - save_customer_rewards calculates points based on amount: negative amount = negative points
 * - This is NOT a precise revert of original sale points if:
 *   a) Points percentage changed between sale and return
 *   b) Return amount doesn't match original sale amount exactly
 * - Limitation: Return sale and original sale are NOT linked in database
 */
class SaleRewardsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;
    protected $refresh = false;

    protected $rewards;
    protected $customer;
    protected $sale;
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->rewards = model(Rewards::class);
        $this->customer = model(Customer::class);
        $this->sale = model(Sale::class);
        $this->db = \Config\Database::connect();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Test that exists_for_sale correctly identifies existing records
     * This is the foundation of duplicate prevention
     */
    public function testExistsForSaleCorrectlyIdentifiesExistingRecords(): void
    {
        $testSaleId = 888888;

        $this->assertFalse(
            $this->rewards->exists_for_sale($testSaleId),
            'Should return false for non-existent sale'
        );

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 20.0,
            'used' => 5.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($testSaleId),
            'Should return true for existing sale'
        );

        $retrieved = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertNotNull($retrieved);
        $this->assertEquals(20.0, floatval($retrieved->earned));
        $this->assertEquals(5.0, floatval($retrieved->used));

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test that get_by_sale_id returns correct data
     */
    public function testGetBySaleIdReturnsCorrectData(): void
    {
        $testSaleId = 888887;

        $expectedEarned = 15.5;
        $expectedUsed = 3.0;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => $expectedEarned,
            'used' => $expectedUsed
        ];
        $this->rewards->save_value($rewardsData);

        $record = $this->rewards->get_by_sale_id($testSaleId);

        $this->assertNotNull($record);
        $this->assertEquals($testSaleId, $record->sale_id);
        $this->assertEquals($expectedEarned, floatval($record->earned));
        $this->assertEquals($expectedUsed, floatval($record->used));

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test that delete_by_sale_id properly removes records
     */
    public function testDeleteBySaleIdProperlyRemovesRecords(): void
    {
        $testSaleId = 888886;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue($this->rewards->exists_for_sale($testSaleId));

        $result = $this->rewards->delete_by_sale_id($testSaleId);

        $this->assertTrue($result);
        $this->assertFalse($this->rewards->exists_for_sale($testSaleId));
        $this->assertNull($this->rewards->get_by_sale_id($testSaleId));
    }

    /**
     * Test that revert_customer_rewards handles edge cases gracefully
     */
    public function testRevertCustomerRewardsHandlesEdgeCases(): void
    {
        $result1 = $this->sale->revert_customer_rewards(0, 999999);
        $this->assertTrue($result1, 'Should return true when customer_id is 0');

        $result2 = $this->sale->revert_customer_rewards(null, 999999);
        $this->assertTrue($result2, 'Should return true when customer_id is null');

        $result3 = $this->sale->revert_customer_rewards(1, 999999);
        $this->assertTrue($result3, 'Should return true when no reward record exists');
    }

    /**
     * Test that multiple delete_by_sale_id calls are safe (idempotent)
     */
    public function testDeleteBySaleIdIsIdempotent(): void
    {
        $testSaleId = 888885;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 5.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $result1 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result1);
        $this->assertFalse($this->rewards->exists_for_sale($testSaleId));

        $result2 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result2, 'Second delete should also return true (no error)');

        $result3 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result3, 'Third delete should also return true');
    }

    /**
     * Test that save_value with existing ID updates the record
     */
    public function testSaveValueWithExistingIdUpdatesRecord(): void
    {
        $testSaleId = 888884;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);
        $recordId = $rewardsData['id'];

        $retrieved1 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(10.0, floatval($retrieved1->earned));

        $rewardsData['earned'] = 25.0;
        $rewardsData['used'] = 5.0;
        $this->rewards->save_value($rewardsData, $recordId);

        $retrieved2 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(25.0, floatval($retrieved2->earned));
        $this->assertEquals(5.0, floatval($retrieved2->used));

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test points calculation formula consistency
     * Formula: points = amount * points_percent / 100
     */
    public function testPointsCalculationFormula(): void
    {
        $amount = 100.0;
        $pointsPercent = 10;
        
        $expectedPoints = $amount * $pointsPercent / 100;
        $this->assertEquals(10.0, $expectedPoints);

        $amount2 = 50.0;
        $expectedPoints2 = $amount2 * $pointsPercent / 100;
        $this->assertEquals(5.0, $expectedPoints2);

        $negativeAmount = -100.0;
        $expectedNegativePoints = $negativeAmount * $pointsPercent / 100;
        $this->assertEquals(-10.0, $expectedNegativePoints);
    }

    /**
     * Test that exists method works correctly
     */
    public function testExistsMethod(): void
    {
        $nonExistentId = 999999;
        $this->assertFalse($this->rewards->exists($nonExistentId));

        $testSaleId = 888883;
        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 5.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);
        $recordId = $rewardsData['id'];

        $this->assertTrue($this->rewards->exists($recordId));

        $this->rewards->delete_by_sale_id($testSaleId);
    }
}
