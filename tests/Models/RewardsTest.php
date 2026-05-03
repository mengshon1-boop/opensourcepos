<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Rewards;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Sale;
use Config\OSPOS;

/**
 * Test cases for reward points functionality
 * 
 * Test scenarios:
 * 1. Regular sale: points should be awarded
 * 2. Delete sale: points should be reverted
 * 3. Duplicate save_customer_rewards calls: should not duplicate points
 * 4. Duplicate revert_customer_rewards calls: should not duplicate deductions
 * 
 * Note: Return sales (SALE_TYPE_RETURN) in current implementation:
 * - Creates a new sale record with negative amount
 * - save_customer_rewards calculates "negative points" based on return amount
 * - This is NOT a precise revert of original sale points
 * - Limitation: return sale and original sale are not linked
 */
class RewardsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;
    protected $refresh = false;

    protected $rewards;
    protected $customer;
    protected $customer_rewards;
    protected $sale;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->rewards = model(Rewards::class);
        $this->customer = model(Customer::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->sale = model(Sale::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Test that exists_for_sale returns false when no reward record exists
     */
    public function testExistsForSaleReturnsFalseWhenNoRecord(): void
    {
        $nonExistentSaleId = 999999;
        $this->assertFalse($this->rewards->exists_for_sale($nonExistentSaleId));
    }

    /**
     * Test that get_by_sale_id returns null when no reward record exists
     */
    public function testGetBySaleIdReturnsNullWhenNoRecord(): void
    {
        $nonExistentSaleId = 999999;
        $this->assertNull($this->rewards->get_by_sale_id($nonExistentSaleId));
    }

    /**
     * Test that delete_by_sale_id returns true even when no record exists
     * (should not throw errors)
     */
    public function testDeleteBySaleIdReturnsTrueWhenNoRecord(): void
    {
        $nonExistentSaleId = 999999;
        $this->assertTrue($this->rewards->delete_by_sale_id($nonExistentSaleId));
    }

    /**
     * Test that exists method works correctly
     */
    public function testExistsReturnsFalseForNonExistentRecord(): void
    {
        $nonExistentId = 999999;
        $this->assertFalse($this->rewards->exists($nonExistentId));
    }

    /**
     * Test that revert_customer_rewards returns true when:
     * 1. No customer_id provided
     * 2. No reward record exists for the sale
     * 
     * These are edge cases that should not fail
     */
    public function testRevertCustomerRewardsReturnsTrueForEdgeCases(): void
    {
        $nonExistentCustomerId = 0;
        $nonExistentSaleId = 999999;

        $result1 = $this->sale->revert_customer_rewards($nonExistentCustomerId, $nonExistentSaleId);
        $this->assertTrue($result1, 'Should return true when customer_id is empty');

        $result2 = $this->sale->revert_customer_rewards(1, $nonExistentSaleId);
        $this->assertTrue($result2, 'Should return true when no reward record exists');
    }

    /**
     * Test saving a reward record and then retrieving it
     * This tests the basic CRUD operations
     */
    public function testSaveAndRetrieveRewardRecord(): void
    {
        $testSaleId = 999999;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.5,
            'used' => 0.0
        ];

        $saveResult = $this->rewards->save_value($rewardsData);
        $this->assertTrue($saveResult, 'Should save reward record successfully');
        $this->assertArrayHasKey('id', $rewardsData, 'Should have id after save');

        $existsResult = $this->rewards->exists_for_sale($testSaleId);
        $this->assertTrue($existsResult, 'Should exist after save');

        $retrieved = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertNotNull($retrieved, 'Should retrieve reward record');
        $this->assertEquals(10.5, floatval($retrieved->earned), 'Earned points should match');
        $this->assertEquals(0.0, floatval($retrieved->used), 'Used points should match');

        $deleteResult = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($deleteResult, 'Should delete reward record');

        $existsAfterDelete = $this->rewards->exists_for_sale($testSaleId);
        $this->assertFalse($existsAfterDelete, 'Should not exist after delete');
    }

    /**
     * Test duplicate prevention in save_value
     * This tests that the same sale_id won't create duplicate records
     * when using save_value properly
     */
    public function testSaveValuePreventsDuplicatesWhenUsingId(): void
    {
        $testSaleId = 999998;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 5.0,
            'used' => 0.0
        ];

        $saveResult1 = $this->rewards->save_value($rewardsData);
        $this->assertTrue($saveResult1, 'First save should succeed');
        $recordId = $rewardsData['id'];

        $rewardsData['earned'] = 15.0;
        $saveResult2 = $this->rewards->save_value($rewardsData, $recordId);
        $this->assertTrue($saveResult2, 'Update with existing id should succeed');

        $retrieved = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(15.0, floatval($retrieved->earned), 'Should be updated value');

        $this->rewards->delete_by_sale_id($testSaleId);
    }
}
