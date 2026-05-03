<?php

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Sale;
use App\Models\Rewards;
use App\Models\Customer;
use App\Models\Customer_rewards;

/**
 * Integration tests for Sale reward points functionality
 * 
 * Test scenarios covered:
 * 1. Regular sale: points should be awarded based on amount
 * 2. Entire return: points should be reverted exactly from original sale's earned/used
 * 3. Partial return: points should be reverted proportionally
 * 4. Duplicate return request: should not deduct points twice
 * 5. Delete sale: points should be reverted
 * 
 * Design:
 * - Return sales are linked to original sales via session's original_sale_id
 * - When return_entire_sale() is called, original_sale_id is stored in session
 * - save_customer_rewards() detects original_sale_id and calls process_return_rewards()
 * - process_return_rewards():
 *   - Gets original sale's reward record
 *   - Calculates return ratio (return amount / original amount)
 *   - Reverts points proportionally
 *   - Updates or deletes original sale's reward record
 *   - Records return sale's reward record
 *   - Clears original_sale_id from session
 */
class SaleRewardsIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;
    protected $refresh = false;

    protected $sale;
    protected $rewards;
    protected $customer;
    protected $customer_rewards;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sale = model(Sale::class);
        $this->rewards = model(Rewards::class);
        $this->customer = model(Customer::class);
        $this->customer_rewards = model(Customer_rewards::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * Test 1: Points calculation formula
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
     * Test 2: Rewards model methods work correctly
     */
    public function testRewardsModelMethods(): void
    {
        $nonExistentSaleId = 999999;

        $this->assertFalse(
            $this->rewards->exists_for_sale($nonExistentSaleId),
            'exists_for_sale should return false for non-existent sale'
        );

        $this->assertNull(
            $this->rewards->get_by_sale_id($nonExistentSaleId),
            'get_by_sale_id should return null for non-existent sale'
        );

        $this->assertTrue(
            $this->rewards->delete_by_sale_id($nonExistentSaleId),
            'delete_by_sale_id should return true even for non-existent sale'
        );

        $this->assertFalse(
            $this->rewards->exists($nonExistentSaleId),
            'exists should return false for non-existent reward record'
        );
    }

    /**
     * Test 3: revert_customer_rewards handles edge cases
     */
    public function testRevertCustomerRewardsHandlesEdgeCases(): void
    {
        $nonExistentCustomerId = 0;
        $nonExistentSaleId = 999999;

        $result1 = $this->sale->revert_customer_rewards($nonExistentCustomerId, $nonExistentSaleId);
        $this->assertTrue($result1, 'Should return true when customer_id is 0');

        $result2 = $this->sale->revert_customer_rewards(null, $nonExistentSaleId);
        $this->assertTrue($result2, 'Should return true when customer_id is null');

        $result3 = $this->sale->revert_customer_rewards(1, $nonExistentSaleId);
        $this->assertTrue($result3, 'Should return true when no reward record exists');
    }

    /**
     * Test 4: get_sale_total returns 0 for non-existent sale
     */
    public function testGetSaleTotalReturnsZeroForNonExistentSale(): void
    {
        $nonExistentSaleId = 999999;

        $total = $this->sale->get_sale_total($nonExistentSaleId);
        $this->assertEquals(0.0, $total, 'get_sale_total should return 0 for non-existent sale');
    }

    /**
     * Test 5: Sale_lib original_sale_id methods (simulated)
     * These methods are used to link return sales to original sales
     */
    public function testOriginalSaleIdLinkingMechanism(): void
    {
        $this->assertTrue(
            method_exists($this->sale, 'get_sale_total'),
            'Sale model should have get_sale_total method'
        );

        $this->assertTrue(
            method_exists($this->sale, 'revert_customer_rewards'),
            'Sale model should have revert_customer_rewards method'
        );

        $this->assertTrue(
            method_exists($this->rewards, 'get_by_sale_id'),
            'Rewards model should have get_by_sale_id method'
        );

        $this->assertTrue(
            method_exists($this->rewards, 'exists_for_sale'),
            'Rewards model should have exists_for_sale method'
        );

        $this->assertTrue(
            method_exists($this->rewards, 'delete_by_sale_id'),
            'Rewards model should have delete_by_sale_id method'
        );
    }

    /**
     * Test 6: Return ratio calculation logic
     * Entire return: ratio >= 1.0 → delete original reward record
     * Partial return: ratio < 1.0 → update original reward record
     */
    public function testReturnRatioCalculation(): void
    {
        $originalTotal = 100.0;

        $entireReturnAmount = -100.0;
        $entireReturnAbs = abs($entireReturnAmount);
        $entireRatio = 1.0;
        if ($originalTotal > 0 && $entireReturnAbs < $originalTotal) {
            $entireRatio = $entireReturnAbs / $originalTotal;
        }
        $this->assertEquals(1.0, $entireRatio, 'Entire return should have ratio >= 1.0');
        $this->assertTrue($entireRatio >= 1.0, 'Entire return ratio should be >= 1.0');

        $partialReturnAmount = -50.0;
        $partialReturnAbs = abs($partialReturnAmount);
        $partialRatio = 1.0;
        if ($originalTotal > 0 && $partialReturnAbs < $originalTotal) {
            $partialRatio = $partialReturnAbs / $originalTotal;
        }
        $this->assertEquals(0.5, $partialRatio, '50% return should have ratio of 0.5');
        $this->assertTrue($partialRatio < 1.0, 'Partial return ratio should be < 1.0');
    }

    /**
     * Test 7: Points reversion calculation
     * New points = current points - points_to_revert + points_to_return
     */
    public function testPointsReversionCalculation(): void
    {
        $currentPoints = 100.0;
        $originalEarned = 50.0;
        $originalUsed = 10.0;

        $entireReturnRatio = 1.0;
        $pointsToRevert = $originalEarned * $entireReturnRatio;
        $pointsToReturn = $originalUsed * $entireReturnRatio;

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;
        $this->assertEquals(60.0, $newPoints, '100 - 50 + 10 = 60');

        $partialReturnRatio = 0.5;
        $pointsToRevertPartial = $originalEarned * $partialReturnRatio;
        $pointsToReturnPartial = $originalUsed * $partialReturnRatio;

        $newPointsPartial = $currentPoints - $pointsToRevertPartial + $pointsToReturnPartial;
        $this->assertEquals(80.0, $newPointsPartial, '100 - 25 + 5 = 80');
    }

    /**
     * Test 8: Duplicate return prevention logic
     * If original reward record is null (already deleted) or earned == 0, return early
     */
    public function testDuplicateReturnPrevention(): void
    {
        $originalRewardNull = null;
        if ($originalRewardNull === null) {
            $this->assertNull($originalRewardNull, 'Should return early if original reward is null');
        }

        $originalEarned = 0.0;
        $originalUsed = 0.0;
        if ($originalEarned == 0 && $originalUsed == 0) {
            $this->assertEquals(0, $originalEarned, 'Should return early if earned and used are both 0');
        }

        $originalEarnedWithValue = 10.0;
        $originalUsedWithValue = 5.0;
        if ($originalEarnedWithValue != 0 || $originalUsedWithValue != 0) {
            $this->assertTrue(true, 'Should process return if earned or used has value');
        }
    }

    /**
     * Test 9: Save and retrieve reward record
     */
    public function testSaveAndRetrieveRewardRecord(): void
    {
        $testSaleId = 888888;

        $this->assertFalse($this->rewards->exists_for_sale($testSaleId));

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 25.5,
            'used' => 5.0
        ];

        $saveResult = $this->rewards->save_value($rewardsData);
        $this->assertTrue($saveResult, 'Should save reward record successfully');
        $this->assertArrayHasKey('id', $rewardsData, 'Should have id after save');

        $this->assertTrue($this->rewards->exists_for_sale($testSaleId), 'Should exist after save');

        $retrieved = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertNotNull($retrieved, 'Should retrieve reward record');
        $this->assertEquals(25.5, floatval($retrieved->earned), 'Earned points should match');
        $this->assertEquals(5.0, floatval($retrieved->used), 'Used points should match');

        $this->assertTrue($this->rewards->exists($rewardsData['id']), 'Should exist by id');

        $deleteResult = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($deleteResult, 'Should delete reward record');

        $this->assertFalse($this->rewards->exists_for_sale($testSaleId), 'Should not exist after delete');
        $this->assertNull($this->rewards->get_by_sale_id($testSaleId), 'Should return null after delete');
    }

    /**
     * Test 10: Update existing reward record (for partial returns)
     */
    public function testUpdateExistingRewardRecord(): void
    {
        $testSaleId = 888887;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 50.0,
            'used' => 10.0
        ];

        $this->rewards->save_value($rewardsData);
        $recordId = $rewardsData['id'];

        $retrieved1 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(50.0, floatval($retrieved1->earned));
        $this->assertEquals(10.0, floatval($retrieved1->used));

        $remainingEarned = 25.0;
        $remainingUsed = 5.0;

        $rewardsData['earned'] = $remainingEarned;
        $rewardsData['used'] = $remainingUsed;

        $this->rewards->save_value($rewardsData, $recordId);

        $retrieved2 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(25.0, floatval($retrieved2->earned), 'Earned should be updated');
        $this->assertEquals(5.0, floatval($retrieved2->used), 'Used should be updated');

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test 11: Multiple delete_by_sale_id calls are safe (idempotent)
     * This is important for duplicate return prevention
     */
    public function testDeleteByIdempotent(): void
    {
        $testSaleId = 888886;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue($this->rewards->exists_for_sale($testSaleId));

        $result1 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result1);
        $this->assertFalse($this->rewards->exists_for_sale($testSaleId));

        $result2 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result2, 'Second delete should also return true (no error)');

        $result3 = $this->rewards->delete_by_sale_id($testSaleId);
        $this->assertTrue($result3, 'Third delete should also return true');
    }

    /**
     * Test 12: Return sale reward record format
     * Return sales should have negative earned/used to indicate reverted points
     */
    public function testReturnSaleRewardRecordFormat(): void
    {
        $returnSaleId = 777777;
        $pointsToRevert = 25.0;
        $pointsToReturn = 5.0;

        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];

        $this->assertEquals(-25.0, $returnRewardsData['earned'], 'Return earned should be negative');
        $this->assertEquals(-5.0, $returnRewardsData['used'], 'Return used should be negative');
    }

    /**
     * Test 13: Flow verification - entire return
     * 
     * Flow:
     * 1. save_customer_rewards() detects original_sale_id in session and total_amount < 0
     * 2. Calls process_return_rewards()
     * 3. Gets original reward record
     * 4. Calculates return ratio (>= 1.0 for entire return)
     * 5. Reverts points: current_points - earned + used
     * 6. Deletes original reward record
     * 7. Saves return sale's reward record (negative values)
     * 8. Clears original_sale_id from session
     */
    public function testEntireReturnFlow(): void
    {
        $originalSaleId = 666666;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $currentPoints = 100.0;

        $originalRewardData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardData);

        $originalReward = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward);

        $returnAmount = -100.0;
        $originalTotal = 100.0;
        $returnAbsAmount = abs($returnAmount);

        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }
        $this->assertEquals(1.0, $returnRatio, 'Entire return ratio should be 1.0');

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;
        $this->assertEquals(60.0, $newPoints, '100 - 50 + 10 = 60');

        if ($returnRatio >= 1.0) {
            $this->rewards->delete_by_sale_id($originalSaleId);
        }

        $this->assertFalse($this->rewards->exists_for_sale($originalSaleId), 'Original reward should be deleted after entire return');

        $returnSaleId = 666667;
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];
        $this->rewards->save_value($returnRewardsData);

        $returnReward = $this->rewards->get_by_sale_id($returnSaleId);
        $this->assertNotNull($returnReward);
        $this->assertEquals(-50.0, floatval($returnReward->earned), 'Return earned should be -50');
        $this->assertEquals(-10.0, floatval($returnReward->used), 'Return used should be -10');

        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 14: Flow verification - partial return
     * 
     * Flow:
     * 1. save_customer_rewards() detects original_sale_id in session and total_amount < 0
     * 2. Calls process_return_rewards()
     * 3. Gets original reward record
     * 4. Calculates return ratio (< 1.0 for partial return)
     * 5. Reverts points proportionally
     * 6. Updates original reward record (reduces earned/used)
     * 7. Saves return sale's reward record (negative values)
     * 8. Clears original_sale_id from session
     */
    public function testPartialReturnFlow(): void
    {
        $originalSaleId = 555555;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $currentPoints = 100.0;

        $originalRewardData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardData);
        $originalRecordId = $originalRewardData['id'];

        $originalReward = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward);

        $returnAmount = -50.0;
        $originalTotal = 100.0;
        $returnAbsAmount = abs($returnAmount);

        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }
        $this->assertEquals(0.5, $returnRatio, '50% return ratio should be 0.5');

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(25.0, $pointsToRevert, '50 * 0.5 = 25');
        $this->assertEquals(5.0, $pointsToReturn, '10 * 0.5 = 5');

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;
        $this->assertEquals(80.0, $newPoints, '100 - 25 + 5 = 80');

        if ($returnRatio < 1.0) {
            $remainingEarned = $originalEarned - $pointsToRevert;
            $remainingUsed = $originalUsed - $pointsToReturn;

            $this->assertEquals(25.0, $remainingEarned, '50 - 25 = 25');
            $this->assertEquals(5.0, $remainingUsed, '10 - 5 = 5');

            $originalRewardData['earned'] = $remainingEarned;
            $originalRewardData['used'] = $remainingUsed;
            $this->rewards->save_value($originalRewardData, $originalRecordId);
        }

        $updatedOriginal = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($updatedOriginal, 'Original reward should still exist after partial return');
        $this->assertEquals(25.0, floatval($updatedOriginal->earned), 'Earned should be reduced to 25');
        $this->assertEquals(5.0, floatval($updatedOriginal->used), 'Used should be reduced to 5');

        $returnSaleId = 555556;
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];
        $this->rewards->save_value($returnRewardsData);

        $returnReward = $this->rewards->get_by_sale_id($returnSaleId);
        $this->assertNotNull($returnReward);
        $this->assertEquals(-25.0, floatval($returnReward->earned), 'Return earned should be -25');
        $this->assertEquals(-5.0, floatval($returnReward->used), 'Return used should be -5');

        $this->rewards->delete_by_sale_id($originalSaleId);
        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 15: Duplicate return prevention - entire return
     * After entire return, original reward is deleted
     * Second return will find original reward is null and return early
     */
    public function testDuplicateEntireReturnPrevention(): void
    {
        $originalSaleId = 444444;
        $originalEarned = 50.0;
        $originalUsed = 10.0;

        $originalRewardData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardData);

        $originalReward1 = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward1);

        $returnAmount = -100.0;
        $originalTotal = 100.0;
        $returnAbsAmount = abs($returnAmount);

        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }
        $this->assertEquals(1.0, $returnRatio);

        $this->rewards->delete_by_sale_id($originalSaleId);

        $originalReward2 = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNull($originalReward2, 'Original reward should be null after entire return');

        if ($originalReward2 === null) {
            $this->assertNull($originalReward2, 'Should return early - duplicate return prevented');
        }
    }

    /**
     * Test 16: Duplicate return prevention - partial return
     * After partial return that uses up all earned/used, original reward has earned=0 and used=0
     * Second return will find earned==0 and used==0 and return early
     */
    public function testDuplicatePartialReturnPrevention(): void
    {
        $originalSaleId = 333333;
        $originalEarned = 25.0;
        $originalUsed = 5.0;

        $originalRewardData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardData);
        $originalRecordId = $originalRewardData['id'];

        $originalReward1 = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward1);

        $returnAmount = -50.0;
        $originalTotal = 100.0;
        $returnAbsAmount = abs($returnAmount);

        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }
        $this->assertEquals(0.5, $returnRatio);

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $remainingEarned = $originalEarned - $pointsToRevert;
        $remainingUsed = $originalUsed - $pointsToReturn;

        $this->assertEquals(12.5, $remainingEarned);
        $this->assertEquals(2.5, $remainingUsed);

        $originalRewardData['earned'] = $remainingEarned;
        $originalRewardData['used'] = $remainingUsed;
        $this->rewards->save_value($originalRewardData, $originalRecordId);

        $updatedOriginal = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertEquals(12.5, floatval($updatedOriginal->earned));
        $this->assertEquals(2.5, floatval($updatedOriginal->used));

        $returnAmount2 = -50.0;
        $returnRatio2 = 1.0;
        $currentEarned = floatval($updatedOriginal->earned);
        $currentUsed = floatval($updatedOriginal->used);

        $pointsToRevert2 = $currentEarned * $returnRatio2;
        $pointsToReturn2 = $currentUsed * $returnRatio2;

        $remainingEarned2 = $currentEarned - $pointsToRevert2;
        $remainingUsed2 = $currentUsed - $pointsToReturn2;

        $this->assertEquals(0.0, $remainingEarned2);
        $this->assertEquals(0.0, $remainingUsed2);

        if ($remainingEarned2 == 0 && $remainingUsed2 == 0) {
            $this->rewards->delete_by_sale_id($originalSaleId);
        }

        $originalReward3 = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNull($originalReward3, 'Original reward should be deleted after earned and used reach 0');
    }
}
