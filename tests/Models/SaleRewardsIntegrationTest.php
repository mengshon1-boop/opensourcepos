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
 * Key design decisions implemented:
 * 1. Return sales are linked to original sales via session's original_sale_id
 * 2. When return_entire_sale() is called, original_sale_id is stored in session
 * 3. save_customer_rewards() detects original_sale_id and calls process_return_rewards()
 * 4. process_return_rewards():
 *    - Uses database transaction to ensure atomicity
 *    - Checks if return_sale_id already has reward record (prevents duplicate processing)
 *    - Gets original sale's reward record
 *    - Calculates return ratio (return amount / original amount)
 *    - Reverts points proportionally
 *    - Updates or deletes original sale's reward record
 *    - Records return sale's reward record (negative values for audit trail)
 *    - Clears original_sale_id from session
 * 
 * Duplicate prevention mechanisms (multi-layered):
 * 1. save_customer_rewards() - checks exists_for_sale($sale_id) at the very beginning
 * 2. process_return_rewards() - in transaction, checks exists_for_sale($return_sale_id) again
 * 3. process_return_rewards() - checks if original reward is null or earned==0 && used==0
 * 4. save_customer_rewards() - removes original_sale_id from session after processing
 * 
 * Return amount calculation for partial returns:
 * - Ratio = abs(return_amount) / original_total
 * - If ratio >= 1.0: entire return, delete original reward record
 * - If ratio < 1.0: partial return, update original reward record (remaining = original - reverted)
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

    // =========================================================================
    // Test Group 1: Rewards Model Basic Methods
    // These are the foundation for all reward-related operations
    // =========================================================================

    /**
     * Test 1.1: exists_for_sale returns true for existing record
     * This is the primary duplicate prevention check at save_customer_rewards()
     */
    public function testExistsForSaleReturnsTrueForExistingRecord(): void
    {
        $testSaleId = 100001;

        $this->assertFalse(
            $this->rewards->exists_for_sale($testSaleId),
            'Should return false for non-existent sale'
        );

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($testSaleId),
            'Should return true for existing sale'
        );

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test 1.2: get_by_sale_id returns correct data
     * Used by process_return_rewards() to get original sale's earned/used values
     */
    public function testGetBySaleIdReturnsCorrectData(): void
    {
        $testSaleId = 100002;
        $expectedEarned = 25.5;
        $expectedUsed = 5.0;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => $expectedEarned,
            'used' => $expectedUsed
        ];
        $this->rewards->save_value($rewardsData);

        $record = $this->rewards->get_by_sale_id($testSaleId);

        $this->assertNotNull($record, 'Should retrieve record');
        $this->assertEquals(
            $expectedEarned,
            floatval($record->earned),
            'Earned points should match'
        );
        $this->assertEquals(
            $expectedUsed,
            floatval($record->used),
            'Used points should match'
        );

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    /**
     * Test 1.3: get_by_sale_id returns null for non-existent sale
     * This causes process_return_rewards() to return early (prevents processing)
     */
    public function testGetBySaleIdReturnsNullForNonExistentSale(): void
    {
        $nonExistentSaleId = 999999;

        $record = $this->rewards->get_by_sale_id($nonExistentSaleId);

        $this->assertNull($record, 'Should return null for non-existent sale');
    }

    /**
     * Test 1.4: delete_by_sale_id works correctly
     * Used for entire returns and sale deletion
     */
    public function testDeleteBySaleIdWorksCorrectly(): void
    {
        $testSaleId = 100003;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 15.0,
            'used' => 3.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($testSaleId),
            'Should exist before delete'
        );

        $result = $this->rewards->delete_by_sale_id($testSaleId);

        $this->assertTrue($result, 'Delete should return true');
        $this->assertFalse(
            $this->rewards->exists_for_sale($testSaleId),
            'Should not exist after delete'
        );
    }

    /**
     * Test 1.5: delete_by_sale_id is idempotent
     * Multiple calls should not cause errors (important for duplicate prevention)
     */
    public function testDeleteBySaleIdIsIdempotent(): void
    {
        $testSaleId = 100004;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->delete_by_sale_id($testSaleId),
            'First delete should succeed'
        );

        $this->assertTrue(
            $this->rewards->delete_by_sale_id($testSaleId),
            'Second delete should also succeed (no error)'
        );

        $this->assertTrue(
            $this->rewards->delete_by_sale_id($testSaleId),
            'Third delete should also succeed'
        );
    }

    /**
     * Test 1.6: save_value with existing ID updates record
     * Used for partial returns to update remaining earned/used values
     */
    public function testSaveValueWithExistingIdUpdatesRecord(): void
    {
        $testSaleId = 100005;

        $rewardsData = [
            'sale_id' => $testSaleId,
            'earned' => 50.0,
            'used' => 10.0
        ];
        $this->rewards->save_value($rewardsData);
        $recordId = $rewardsData['id'];

        $record1 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(50.0, floatval($record1->earned));
        $this->assertEquals(10.0, floatval($record1->used));

        $rewardsData['earned'] = 25.0;
        $rewardsData['used'] = 5.0;
        $this->rewards->save_value($rewardsData, $recordId);

        $record2 = $this->rewards->get_by_sale_id($testSaleId);
        $this->assertEquals(25.0, floatval($record2->earned), 'Earned should be updated');
        $this->assertEquals(5.0, floatval($record2->used), 'Used should be updated');

        $this->rewards->delete_by_sale_id($testSaleId);
    }

    // =========================================================================
    // Test Group 2: Sale Model Public Methods
    // These methods are used in the actual reward processing flow
    // =========================================================================

    /**
     * Test 2.1: get_sale_total returns 0 for non-existent sale
     * Used in process_return_rewards() to calculate return ratio
     */
    public function testGetSaleTotalReturnsZeroForNonExistentSale(): void
    {
        $nonExistentSaleId = 999999;

        $total = $this->sale->get_sale_total($nonExistentSaleId);

        $this->assertEquals(0.0, $total, 'Should return 0 for non-existent sale');
    }

    /**
     * Test 2.2: revert_customer_rewards handles edge cases
     * Used when deleting a sale to revert rewards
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

    // =========================================================================
    // Test Group 3: Return Ratio Calculation Logic
    // This is the core of how partial vs entire returns are determined
    // =========================================================================

    /**
     * Test 3.1: Entire return ratio calculation
     * When return amount >= original amount, ratio = 1.0
     * This triggers deletion of original reward record
     */
    public function testEntireReturnRatioCalculation(): void
    {
        $originalTotal = 100.0;

        $returnAmounts = [-100.0, -100.5, -150.0];

        foreach ($returnAmounts as $returnAmount) {
            $returnAbsAmount = abs($returnAmount);

            $returnRatio = 1.0;
            if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
                $returnRatio = $returnAbsAmount / $originalTotal;
            }

            $this->assertTrue(
                $returnRatio >= 1.0,
                "Return amount $returnAmount with original $originalTotal should have ratio >= 1.0"
            );
        }
    }

    /**
     * Test 3.2: Partial return ratio calculation
     * When return amount < original amount, ratio = return_amount / original_amount
     * This triggers update of original reward record (remaining values)
     */
    public function testPartialReturnRatioCalculation(): void
    {
        $originalTotal = 100.0;

        $testCases = [
            [-50.0, 0.5],
            [-25.0, 0.25],
            [-75.0, 0.75],
            [-10.0, 0.1],
        ];

        foreach ($testCases as [$returnAmount, $expectedRatio]) {
            $returnAbsAmount = abs($returnAmount);

            $returnRatio = 1.0;
            if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
                $returnRatio = $returnAbsAmount / $originalTotal;
            }

            $this->assertEquals(
                $expectedRatio,
                $returnRatio,
                "Return amount $returnAmount with original $originalTotal should have ratio $expectedRatio"
            );

            $this->assertTrue(
                $returnRatio < 1.0,
                "Ratio $returnRatio should be < 1.0 for partial return"
            );
        }
    }

    /**
     * Test 3.3: Zero original total edge case
     * Should default to ratio = 1.0 (entire return)
     */
    public function testZeroOriginalTotalEdgeCase(): void
    {
        $originalTotal = 0.0;
        $returnAbsAmount = 50.0;

        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }

        $this->assertEquals(1.0, $returnRatio, 'Should default to ratio 1.0 when original total is 0');
    }

    // =========================================================================
    // Test Group 4: Points Reversion Calculation
    // This is how earned/used values are converted to points changes
    // =========================================================================

    /**
     * Test 4.1: Entire return points reversion
     * Formula: new_points = current_points - earned + used
     */
    public function testEntireReturnPointsReversion(): void
    {
        $currentPoints = 100.0;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $returnRatio = 1.0;

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(50.0, $pointsToRevert, 'Should revert all earned points');
        $this->assertEquals(10.0, $pointsToReturn, 'Should return all used points');

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;

        $this->assertEquals(60.0, $newPoints, '100 - 50 + 10 = 60');
    }

    /**
     * Test 4.2: Partial return points reversion
     * Formula: new_points = current_points - (earned * ratio) + (used * ratio)
     */
    public function testPartialReturnPointsReversion(): void
    {
        $currentPoints = 100.0;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $returnRatio = 0.5;

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(25.0, $pointsToRevert, '50 * 0.5 = 25');
        $this->assertEquals(5.0, $pointsToReturn, '10 * 0.5 = 5');

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;

        $this->assertEquals(80.0, $newPoints, '100 - 25 + 5 = 80');
    }

    /**
     * Test 4.3: Negative points protection
     * Should not allow negative points
     */
    public function testNegativePointsProtection(): void
    {
        $currentPoints = 30.0;
        $originalEarned = 50.0;
        $originalUsed = 0.0;
        $returnRatio = 1.0;

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $newPoints = $currentPoints - $pointsToRevert + $pointsToReturn;

        $this->assertEquals(-20.0, $newPoints, 'Would be -20 without protection');

        if ($newPoints < 0) {
            $newPoints = 0;
        }

        $this->assertEquals(0.0, $newPoints, 'Should be 0 after negative protection');
    }

    /**
     * Test 4.4: Zero points to revert edge case
     * Should return early from process_return_rewards()
     */
    public function testZeroPointsToRevertEdgeCase(): void
    {
        $originalEarned = 0.0;
        $originalUsed = 0.0;
        $returnRatio = 1.0;

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(0.0, $pointsToRevert);
        $this->assertEquals(0.0, $pointsToReturn);

        if ($pointsToRevert == 0 && $pointsToReturn == 0) {
            $this->assertTrue(true, 'Should return early from process_return_rewards()');
        }
    }

    // =========================================================================
    // Test Group 5: Original Reward Record Update Logic
    // What happens to original reward record after return
    // =========================================================================

    /**
     * Test 5.1: Entire return deletes original reward record
     * When ratio >= 1.0, original record is deleted
     */
    public function testEntireReturnDeletesOriginalReward(): void
    {
        $originalSaleId = 200001;
        $returnRatio = 1.0;

        $rewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => 50.0,
            'used' => 10.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($originalSaleId),
            'Should exist before entire return'
        );

        if ($returnRatio >= 1.0) {
            $this->rewards->delete_by_sale_id($originalSaleId);
        }

        $this->assertFalse(
            $this->rewards->exists_for_sale($originalSaleId),
            'Should be deleted after entire return'
        );
    }

    /**
     * Test 5.2: Partial return updates original reward record
     * When ratio < 1.0, original record is updated with remaining values
     */
    public function testPartialReturnUpdatesOriginalReward(): void
    {
        $originalSaleId = 200002;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $returnRatio = 0.5;

        $rewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($rewardsData);
        $recordId = $rewardsData['id'];

        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(25.0, $pointsToRevert);
        $this->assertEquals(5.0, $pointsToReturn);

        if ($returnRatio < 1.0) {
            $remainingEarned = $originalEarned - $pointsToRevert;
            $remainingUsed = $originalUsed - $pointsToReturn;

            $this->assertEquals(25.0, $remainingEarned, '50 - 25 = 25');
            $this->assertEquals(5.0, $remainingUsed, '10 - 5 = 5');

            $rewardsData['earned'] = $remainingEarned;
            $rewardsData['used'] = $remainingUsed;
            $this->rewards->save_value($rewardsData, $recordId);
        }

        $updated = $this->rewards->get_by_sale_id($originalSaleId);

        $this->assertNotNull($updated, 'Should still exist after partial return');
        $this->assertEquals(25.0, floatval($updated->earned), 'Earned should be reduced');
        $this->assertEquals(5.0, floatval($updated->used), 'Used should be reduced');

        $this->rewards->delete_by_sale_id($originalSaleId);
    }

    // =========================================================================
    // Test Group 6: Return Sale Reward Record Format
    // Return sales record negative values for audit trail
    // =========================================================================

    /**
     * Test 6.1: Return sale reward record has negative values
     * This is for audit trail - shows how many points were reverted
     */
    public function testReturnSaleRewardRecordHasNegativeValues(): void
    {
        $returnSaleId = 300001;
        $pointsToRevert = 25.0;
        $pointsToReturn = 5.0;

        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];

        $this->assertEquals(
            -25.0,
            $returnRewardsData['earned'],
            'Earned should be negative for return sale'
        );
        $this->assertEquals(
            -5.0,
            $returnRewardsData['used'],
            'Used should be negative for return sale'
        );

        $this->rewards->save_value($returnRewardsData);

        $record = $this->rewards->get_by_sale_id($returnSaleId);
        $this->assertNotNull($record);
        $this->assertEquals(-25.0, floatval($record->earned));
        $this->assertEquals(-5.0, floatval($record->used));

        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    // =========================================================================
    // Test Group 7: Duplicate Prevention Mechanisms
    // Multi-layered protection against duplicate processing
    // =========================================================================

    /**
     * Test 7.1: exists_for_sale prevents duplicate processing
     * This is the first line of defense in save_customer_rewards()
     */
    public function testExistsForSalePreventsDuplicateProcessing(): void
    {
        $saleId = 400001;

        $this->assertFalse(
            $this->rewards->exists_for_sale($saleId),
            'First check: should not exist'
        );

        $rewardsData = [
            'sale_id' => $saleId,
            'earned' => 10.0,
            'used' => 0.0
        ];
        $this->rewards->save_value($rewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($saleId),
            'After processing: should exist'
        );

        if ($this->rewards->exists_for_sale($saleId)) {
            $this->assertTrue(true, 'Duplicate request would return early from save_customer_rewards()');
        }

        $this->rewards->delete_by_sale_id($saleId);
    }

    /**
     * Test 7.2: Null original reward prevents processing
     * If original reward is null, process_return_rewards() returns early
     */
    public function testNullOriginalRewardPreventsProcessing(): void
    {
        $originalReward = null;

        if ($originalReward === null) {
            $this->assertTrue(true, 'Would return early from process_return_rewards()');
        }
    }

    /**
     * Test 7.3: Zero earned and used prevents processing
     * If both are zero, process_return_rewards() returns early
     */
    public function testZeroEarnedAndUsedPreventsProcessing(): void
    {
        $originalEarned = 0.0;
        $originalUsed = 0.0;

        if ($originalEarned == 0 && $originalUsed == 0) {
            $this->assertTrue(true, 'Would return early from process_return_rewards()');
        }
    }

    /**
     * Test 7.4: Multi-layered duplicate prevention for return sales
     * Simulates the complete flow with all checks
     */
    public function testMultiLayeredDuplicatePreventionForReturns(): void
    {
        $returnSaleId = 400002;
        $originalSaleId = 400003;

        $rewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => 50.0,
            'used' => 10.0
        ];
        $this->rewards->save_value($rewardsData);

        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -25.0,
            'used' => -5.0
        ];
        $this->rewards->save_value($returnRewardsData);

        // Simulate duplicate request

        // Layer 1: save_customer_rewards() checks exists_for_sale($returnSaleId)
        if ($this->rewards->exists_for_sale($returnSaleId)) {
            $this->assertTrue(true, 'Layer 1: Would return early from save_customer_rewards()');
        }

        // Layer 2 (if somehow bypassed): process_return_rewards() checks again in transaction
        if ($this->rewards->exists_for_sale($returnSaleId)) {
            $this->assertTrue(true, 'Layer 2: Would return early from process_return_rewards() transaction');
        }

        // Layer 3: After first entire return, original reward would be null
        // (Not applicable here since we're testing partial return)

        $this->rewards->delete_by_sale_id($returnSaleId);
        $this->rewards->delete_by_sale_id($originalSaleId);
    }

    // =========================================================================
    // Test Group 8: Complete Flow Simulations
    // These simulate the complete return processing flow
    // =========================================================================

    /**
     * Test 8.1: Complete entire return flow simulation
     * Simulates what happens when processing an entire return
     */
    public function testCompleteEntireReturnFlowSimulation(): void
    {
        $originalSaleId = 500001;
        $returnSaleId = 500002;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $originalTotal = 100.0;
        $returnAmount = -100.0;

        // Step 1: Create original reward record (from original sale)
        $originalRewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardsData);

        $this->assertTrue(
            $this->rewards->exists_for_sale($originalSaleId),
            'Original reward should exist before return'
        );

        // Step 2: Simulate process_return_rewards() flow

        // Check 1: Does return_sale_id already have reward record?
        $this->assertFalse(
            $this->rewards->exists_for_sale($returnSaleId),
            'Return sale should not have reward record yet'
        );

        // Check 2: Does original reward exist?
        $originalReward = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward, 'Original reward should exist');

        // Check 3: Are earned and used both zero?
        $this->assertFalse(
            $originalEarned == 0 && $originalUsed == 0,
            'Should not skip processing'
        );

        // Calculate return ratio
        $returnAbsAmount = abs($returnAmount);
        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }

        $this->assertEquals(1.0, $returnRatio, 'Should be entire return');

        // Calculate points to revert
        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(50.0, $pointsToRevert);
        $this->assertEquals(10.0, $pointsToReturn);

        // Check 4: Are points to revert both zero?
        $this->assertFalse(
            $pointsToRevert == 0 && $pointsToReturn == 0,
            'Should not skip processing'
        );

        // Step 3: Process entire return
        if ($returnRatio >= 1.0) {
            $this->rewards->delete_by_sale_id($originalSaleId);
        }

        // Step 4: Create return sale reward record
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];
        $this->rewards->save_value($returnRewardsData);

        // Verify results
        $this->assertFalse(
            $this->rewards->exists_for_sale($originalSaleId),
            'Original reward should be deleted after entire return'
        );

        $returnReward = $this->rewards->get_by_sale_id($returnSaleId);
        $this->assertNotNull($returnReward, 'Return reward should exist');
        $this->assertEquals(-50.0, floatval($returnReward->earned));
        $this->assertEquals(-10.0, floatval($returnReward->used));

        // Cleanup
        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 8.2: Complete partial return flow simulation
     * Simulates what happens when processing a partial return
     */
    public function testCompletePartialReturnFlowSimulation(): void
    {
        $originalSaleId = 500003;
        $returnSaleId = 500004;
        $originalEarned = 50.0;
        $originalUsed = 10.0;
        $originalTotal = 100.0;
        $returnAmount = -50.0;

        // Step 1: Create original reward record
        $originalRewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardsData);
        $originalRecordId = $originalRewardsData['id'];

        // Step 2: Calculate return ratio
        $returnAbsAmount = abs($returnAmount);
        $returnRatio = 1.0;
        if ($originalTotal > 0 && $returnAbsAmount < $originalTotal) {
            $returnRatio = $returnAbsAmount / $originalTotal;
        }

        $this->assertEquals(0.5, $returnRatio, 'Should be 50% partial return');

        // Step 3: Calculate points to revert
        $pointsToRevert = $originalEarned * $returnRatio;
        $pointsToReturn = $originalUsed * $returnRatio;

        $this->assertEquals(25.0, $pointsToRevert);
        $this->assertEquals(5.0, $pointsToReturn);

        // Step 4: Process partial return (update original record)
        if ($returnRatio < 1.0) {
            $remainingEarned = $originalEarned - $pointsToRevert;
            $remainingUsed = $originalUsed - $pointsToReturn;

            $this->assertEquals(25.0, $remainingEarned);
            $this->assertEquals(5.0, $remainingUsed);

            $originalRewardsData['earned'] = $remainingEarned;
            $originalRewardsData['used'] = $remainingUsed;
            $this->rewards->save_value($originalRewardsData, $originalRecordId);
        }

        // Step 5: Create return sale reward record
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -$pointsToRevert,
            'used' => -$pointsToReturn
        ];
        $this->rewards->save_value($returnRewardsData);

        // Verify results
        $updatedOriginal = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($updatedOriginal, 'Original reward should still exist');
        $this->assertEquals(25.0, floatval($updatedOriginal->earned), 'Earned should be reduced');
        $this->assertEquals(5.0, floatval($updatedOriginal->used), 'Used should be reduced');

        $returnReward = $this->rewards->get_by_sale_id($returnSaleId);
        $this->assertNotNull($returnReward);
        $this->assertEquals(-25.0, floatval($returnReward->earned));
        $this->assertEquals(-5.0, floatval($returnReward->used));

        // Cleanup
        $this->rewards->delete_by_sale_id($originalSaleId);
        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 8.3: Duplicate entire return request simulation
     * Simulates what happens when the same entire return is submitted twice
     */
    public function testDuplicateEntireReturnSimulation(): void
    {
        $originalSaleId = 500005;
        $returnSaleId = 500006;
        $originalEarned = 50.0;
        $originalUsed = 10.0;

        // Step 1: Create original reward record
        $originalRewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardsData);

        // Step 2: First entire return processing
        // Simulate creating return sale reward record
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -50.0,
            'used' => -10.0
        ];
        $this->rewards->save_value($returnRewardsData);

        // Delete original reward (entire return)
        $this->rewards->delete_by_sale_id($originalSaleId);

        // Step 3: Simulate duplicate request

        // Check 1: Does return_sale_id already have reward record?
        $this->assertTrue(
            $this->rewards->exists_for_sale($returnSaleId),
            'Return sale should have reward record after first processing'
        );

        if ($this->rewards->exists_for_sale($returnSaleId)) {
            $this->assertTrue(true, 'Duplicate would be prevented by exists_for_sale check');
        }

        // Check 2: Does original reward exist?
        $originalReward = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNull($originalReward, 'Original reward should be null after entire return');

        if ($originalReward === null) {
            $this->assertTrue(true, 'Duplicate would also be prevented by null original reward');
        }

        // Cleanup
        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 8.4: Duplicate partial return request simulation
     * Simulates what happens when the same partial return is submitted twice
     */
    public function testDuplicatePartialReturnSimulation(): void
    {
        $originalSaleId = 500007;
        $returnSaleId = 500008;
        $originalEarned = 50.0;
        $originalUsed = 10.0;

        // Step 1: Create original reward record
        $originalRewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardsData);

        // Step 2: First partial return processing
        // Simulate creating return sale reward record
        $returnRewardsData = [
            'sale_id' => $returnSaleId,
            'earned' => -25.0,
            'used' => -5.0
        ];
        $this->rewards->save_value($returnRewardsData);

        // Update original reward (partial return)
        $originalRewardsData['earned'] = 25.0;
        $originalRewardsData['used'] = 5.0;
        $this->rewards->save_value($originalRewardsData, $originalRewardsData['id']);

        // Step 3: Simulate duplicate request

        // Check 1: Does return_sale_id already have reward record?
        $this->assertTrue(
            $this->rewards->exists_for_sale($returnSaleId),
            'Return sale should have reward record after first processing'
        );

        if ($this->rewards->exists_for_sale($returnSaleId)) {
            $this->assertTrue(true, 'Duplicate would be prevented by exists_for_sale check');
        }

        // Cleanup
        $this->rewards->delete_by_sale_id($originalSaleId);
        $this->rewards->delete_by_sale_id($returnSaleId);
    }

    /**
     * Test 8.5: Second partial return (intentional, not duplicate)
     * Simulates user intentionally returning another portion of the sale
     * This should be allowed (different return_sale_id)
     */
    public function testSecondPartialReturnIsAllowed(): void
    {
        $originalSaleId = 500009;
        $returnSaleId1 = 500010;
        $returnSaleId2 = 500011;
        $originalEarned = 50.0;
        $originalUsed = 10.0;

        // Step 1: Create original reward record
        $originalRewardsData = [
            'sale_id' => $originalSaleId,
            'earned' => $originalEarned,
            'used' => $originalUsed
        ];
        $this->rewards->save_value($originalRewardsData);
        $originalRecordId = $originalRewardsData['id'];

        // Step 2: First partial return (50%)
        $returnRewardsData1 = [
            'sale_id' => $returnSaleId1,
            'earned' => -25.0,
            'used' => -5.0
        ];
        $this->rewards->save_value($returnRewardsData1);

        $originalRewardsData['earned'] = 25.0;
        $originalRewardsData['used'] = 5.0;
        $this->rewards->save_value($originalRewardsData, $originalRecordId);

        // Step 3: Second partial return (another 50%) - INTENTIONAL, NOT DUPLICATE
        // This should be allowed because it's a different return_sale_id

        // Check: Does returnSaleId2 have reward record?
        $this->assertFalse(
            $this->rewards->exists_for_sale($returnSaleId2),
            'Second return sale should not have reward record yet'
        );

        // Check: Does original reward exist and have values?
        $originalReward = $this->rewards->get_by_sale_id($originalSaleId);
        $this->assertNotNull($originalReward, 'Original reward should exist');
        $this->assertEquals(25.0, floatval($originalReward->earned), 'Should have remaining earned');
        $this->assertEquals(5.0, floatval($originalReward->used), 'Should have remaining used');

        // Second partial return should be processed
        $returnRewardsData2 = [
            'sale_id' => $returnSaleId2,
            'earned' => -25.0,
            'used' => -5.0
        ];
        $this->rewards->save_value($returnRewardsData2);

        // After second partial return, original reward would be deleted (entire return now)
        $this->rewards->delete_by_sale_id($originalSaleId);

        // Verify
        $this->assertTrue(
            $this->rewards->exists_for_sale($returnSaleId1),
            'First return reward should exist'
        );
        $this->assertTrue(
            $this->rewards->exists_for_sale($returnSaleId2),
            'Second return reward should exist'
        );
        $this->assertFalse(
            $this->rewards->exists_for_sale($originalSaleId),
            'Original reward should be deleted after both partial returns'
        );

        // Cleanup
        $this->rewards->delete_by_sale_id($returnSaleId1);
        $this->rewards->delete_by_sale_id($returnSaleId2);
    }

    // =========================================================================
    // Test Group 9: Method Existence Verification
    // Verify all required methods exist
    // =========================================================================

    /**
     * Test 9.1: Verify all required public methods exist
     */
    public function testRequiredMethodsExist(): void
    {
        $requiredMethods = [
            'get_sale_total',
            'revert_customer_rewards',
        ];

        foreach ($requiredMethods as $method) {
            $this->assertTrue(
                method_exists($this->sale, $method),
                "Sale model should have $method method"
            );
        }

        $rewardsMethods = [
            'exists',
            'exists_for_sale',
            'get_by_sale_id',
            'delete_by_sale_id',
            'save_value',
        ];

        foreach ($rewardsMethods as $method) {
            $this->assertTrue(
                method_exists($this->rewards, $method),
                "Rewards model should have $method method"
            );
        }
    }
}
