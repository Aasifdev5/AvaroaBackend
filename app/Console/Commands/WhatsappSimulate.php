<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\WhatsAppService;

class WhatsappSimulate extends Command
{
    protected $signature = 'whatsapp:simulate {phone=9876543210} {message?} {--location}';
    protected $description = 'Simulate incoming WhatsApp message for testing flow';

    public function handle(WhatsAppService $whatsapp)
    {
        $phone    = $this->argument('phone');
        $message  = $this->argument('message') ?? $this->ask('Message text', 'I need a cargo from Indore to Bhopal');
        $location = $this->option('location');

        $payload = [
            'from'    => '91' . $phone,
            'message' => $message,
            'type'    => $location ? 'location' : 'text',
        ];

        if ($location) {
            $payload['location'] = [
                'latitude'  => 22.7196,
                'longitude' => 75.8577,
                'address'   => 'Indore'
            ];
        }

        $this->info("Simulating message from +91$phone → \"$message\"");

        $start = microtime(true);

        $result = $whatsapp->handleWebhook($payload);

        $duration = round(microtime(true) - $start, 3);

        $this->newLine();
        $this->info("Duration: {$duration}s");
        $this->info("Result: " . json_encode($result, JSON_PRETTY_PRINT));
    }
}
