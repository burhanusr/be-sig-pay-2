<?php

namespace Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthUserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role->value,
            'permissions' => $this->role->permissions(),
            'authProvider' => $this->auth_provider,
            'lastLoginAt' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
