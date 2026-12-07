<?php

namespace Filament\TeamChat\Database\Factories;

use Filament\TeamChat\Models\Channel;
use Filament\TeamChat\Models\Message;
use Filament\TeamChat\Support\MessageRenderer;
use Illuminate\Database\Eloquent\Factories\Factory;

class MessageFactory extends Factory
{
    protected $model = Message::class;

    public function definition(): array
    {
        $body = $this->faker->sentence();

        return [
            'messageable_type' => (new Channel)->getMorphClass(),
            'messageable_id' => 1,
            'user_id' => 1,
            'body' => $body,
            'body_html' => fn (array $attributes): string => app(MessageRenderer::class)->toHtml($attributes['body']),
        ];
    }
}
