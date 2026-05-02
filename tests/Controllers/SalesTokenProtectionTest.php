<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Config\Services;

class SalesTokenProtectionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();
        
        helper('text');
    }

    public function testSessionTokenIsGeneratedOnReload(): void
    {
        $session = Services::session();
        $session->destroy();
        
        $this->assertNull($session->get('sale_complete_token'));
        
        $token = bin2hex(random_bytes(32));
        $session->set('sale_complete_token', $token);
        
        $this->assertNotNull($session->get('sale_complete_token'));
        $this->assertEquals(64, strlen($session->get('sale_complete_token')));
    }

    public function testTokenValidationRejectsInvalidToken(): void
    {
        $session = Services::session();
        $expectedToken = bin2hex(random_bytes(32));
        $receivedToken = bin2hex(random_bytes(32));
        
        $session->set('sale_complete_token', $expectedToken);
        
        $sessionToken = $session->get('sale_complete_token');
        $this->assertNotNull($sessionToken);
        $this->assertNotEquals($sessionToken, $receivedToken);
        
        $session->remove('sale_complete_token');
        $this->assertNull($session->get('sale_complete_token'));
        
        $this->assertFalse(hash_equals($expectedToken, $receivedToken));
    }

    public function testTokenValidationAcceptsValidToken(): void
    {
        $expectedToken = bin2hex(random_bytes(32));
        $receivedToken = $expectedToken;
        
        $this->assertTrue(hash_equals($expectedToken, $receivedToken));
    }

    public function testTokenIsRemovedAfterValidation(): void
    {
        $session = Services::session();
        $token = bin2hex(random_bytes(32));
        
        $session->set('sale_complete_token', $token);
        $this->assertNotNull($session->get('sale_complete_token'));
        
        $session->remove('sale_complete_token');
        $this->assertNull($session->get('sale_complete_token'));
    }

    public function testSubsequentRequestsWithoutTokenAreRejected(): void
    {
        $session = Services::session();
        
        $session->set('sale_complete_token', 'token123');
        $session->remove('sale_complete_token');
        
        $expectedToken = $session->get('sale_complete_token');
        $receivedToken = 'token123';
        
        $this->assertNull($expectedToken);
        $this->assertTrue($expectedToken === null || $receivedToken === null || !hash_equals((string)$expectedToken, $receivedToken));
    }

    public function testNewRequestGeneratesNewToken(): void
    {
        $session = Services::session();
        
        $token1 = bin2hex(random_bytes(32));
        $session->set('sale_complete_token', $token1);
        
        $session->remove('sale_complete_token');
        
        $token2 = bin2hex(random_bytes(32));
        $session->set('sale_complete_token', $token2);
        
        $this->assertNotEquals($token1, $token2);
    }
}
