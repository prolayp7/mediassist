<?php

use CodeIgniter\Test\CIUnitTestCase;

final class CommonHelperTest extends CIUnitTestCase
{
    public function testDetectsDuplicateKeyExceptionByCode(): void
    {
        $this->assertTrue(isDuplicateKeyException(new RuntimeException('duplicate', 1062)));
    }

    public function testDetectsDuplicateKeyExceptionByMessage(): void
    {
        $this->assertTrue(
            isDuplicateKeyException(new RuntimeException('Duplicate entry for key PRIMARY'))
        );
    }

    public function testReturnsFalseForOtherExceptions(): void
    {
        $this->assertFalse(isDuplicateKeyException(new RuntimeException('connection failed')));
    }
}
