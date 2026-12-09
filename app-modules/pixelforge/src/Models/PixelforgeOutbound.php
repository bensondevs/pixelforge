<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Models;

use Illuminate\Database\Eloquent\Model;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;

/**
 * One recorded call to the Pixelforge API.
 *
 * The row is written by {@see \PromptEdit\Pixelforge\Support\OutboundRecorder} and read by the
 * admin request log, which is the only way to answer "what did we actually send?" after the
 * fact. Everything secret-shaped has already been masked or dropped by the time it gets here, so
 * this table can be kept, dumped and browsed without a second thought about credentials.
 *
 * @property int $id
 * @property PixelforgeOutboundKind $kind
 * @property string $method
 * @property string $url
 * @property array<string, mixed>|null $request_headers
 * @property array<string, mixed>|null $request_body
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_headers
 * @property string|null $response_body
 * @property int|null $duration_ms
 * @property string|null $exception
 * @property string|null $provider_generation_id
 */
class PixelforgeOutbound extends Model
{
    protected $table = 'pixelforge_outbounds';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'method',
        'url',
        'request_headers',
        'request_body',
        'response_status',
        'response_headers',
        'response_body',
        'duration_ms',
        'exception',
        'provider_generation_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => PixelforgeOutboundKind::class,
            'request_headers' => 'array',
            'request_body' => 'array',
            'response_headers' => 'array',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
