<?php

namespace Tests\Feature;

use App\Models\ReturnSummary;
use App\Services\Comms\EmailService;
use App\Services\ReturnEmailService;
use App\Services\ReturnPdfService;
use Mockery;
use Tests\TestCase;

class ReturnEmailTest extends TestCase
{
    private function service(): ReturnEmailService {
        $pdfs = Mockery::mock(ReturnPdfService::class);
        $pdfs->shouldNotReceive('render');
        $email = Mockery::mock(EmailService::class);
        $email->shouldNotReceive('send');

        return new ReturnEmailService($pdfs, $email);
    }

    public function test_password_is_last_four_digits_of_the_first_mobile_number(): void {
        $service = $this->service();

        $this->assertSame('5678', $service->password('0722 345-678'));
        $this->assertSame('5678', $service->password('+254722345678 / 0733000000'));
        $this->assertNull($service->password('12345'));
        $this->assertNull($service->password(null));
    }

    public function test_nothing_is_sent_outside_production(): void {
        $service = $this->service();

        $this->assertFalse($service->environmentAllows());
        // Returns before reading the switch or the return, so no database is touched and nothing is sent
        $service->sendAutomatically(1);
    }
}
