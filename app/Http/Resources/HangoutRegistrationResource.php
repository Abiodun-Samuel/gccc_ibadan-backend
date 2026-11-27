<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HangoutRegistrationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'full_name'       => $this->full_name,
            'gender'          => $this->gender,
            'email'           => $this->email,
            'phone_number'    => $this->phone_number,
            'whatsapp_number' => $this->whatsapp_number,
            'game'            => $this->game,
            'menu'            => $this->menu,
            'support_amount'  => $this->support_amount !== null ? (float) $this->support_amount : null,
            // When their pledge came in (null until an admin marks it).
            'support_received_at' => $this->support_received_at?->toISOString(),
            // Their mat ("Mat 7"), when it's loaded.
            'mat'             => $this->whenLoaded('mat', fn() => $this->mat ? "Mat {$this->mat->number}" : null, null),
            // On the day (null until then): when an admin marked them present,
            // when they played their game and collected their meal, and what
            // they said about the hangout. Admin only.
            'attended_at'     => $this->attended_at?->toISOString(),
            'played_at'       => $this->played_at?->toISOString(),
            'served_at'       => $this->served_at?->toISOString(),
            'feedback'        => $this->feedback,
            'children'        => $this->whenLoaded('children', fn() => $this->children
                ->map(fn($child) => $child->only(['id', 'full_name', 'gender', 'game', 'menu']) + [
                    'attended_at' => $child->attended_at?->toISOString(),
                    'played_at'   => $child->played_at?->toISOString(),
                    'served_at'   => $child->served_at?->toISOString(),
                ])
                ->values()
                ->all()),
            'created_at'      => $this->created_at?->toISOString(),
            'updated_at'      => $this->updated_at?->toISOString(),
        ];
    }
}
