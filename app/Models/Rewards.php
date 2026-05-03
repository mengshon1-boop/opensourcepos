<?php

namespace App\Models;

use CodeIgniter\Model;
use CodeIgniter\Database\ResultInterface;

/**
 * Rewards class
 */

class Rewards extends Model    // TODO: This class is named with plural while the general practice is to name models singular
{
    protected $table = 'sales_reward_points';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'sale_id',
        'earned',
        'used'
    ];

    /**
     * Inserts or updates a rewards
     */
    public function save_value(array &$rewards_data, bool $rewards_id = false): bool
    {
        $builder = $this->db->table('sales_reward_points');
        if (!$rewards_id || !$this->exists($rewards_id)) {
            if ($builder->insert($rewards_data)) {
                $rewards_data['id'] = $this->db->insertID();

                return true;
            }

            return false;
        }

        $builder->where('id', $rewards_id);

        return $builder->update($rewards_data);
    }

    /**
     * Checks if a reward record exists
     */
    public function exists(int $rewards_id): bool
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->where('id', $rewards_id);

        return ($builder->get()->getNumRows() === 1);
    }

    /**
     * Checks if a reward record exists for a sale
     */
    public function exists_for_sale(int $sale_id): bool
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->where('sale_id', $sale_id);

        return ($builder->get()->getNumRows() > 0);
    }

    /**
     * Gets reward record by sale ID
     */
    public function get_by_sale_id(int $sale_id): ?object
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->where('sale_id', $sale_id);
        $query = $builder->get();

        if ($query->getNumRows() === 1) {
            return $query->getRow();
        }

        return null;
    }

    /**
     * Deletes reward record by sale ID
     */
    public function delete_by_sale_id(int $sale_id): bool
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->where('sale_id', $sale_id);

        return $builder->delete();
    }

    /**
     * Gets total earned rewards for a customer (across all sales)
     * Note: This requires joining with sales table to get customer_id
     */
    public function get_total_earned_by_customer(int $customer_id): float
    {
        $builder = $this->db->table('sales_reward_points');
        $builder->select('SUM(earned) as total_earned');
        $builder->join('sales', 'sales_reward_points.sale_id = sales.sale_id', 'inner');
        $builder->where('sales.customer_id', $customer_id);
        $builder->where('sales.sale_status', COMPLETED);

        $result = $builder->get()->getRow();

        return $result->total_earned ?? 0.0;
    }
}
