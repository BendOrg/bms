<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * A reason or note typed into a form: required, text (never a list), at most $max characters, and
     * trimmed. Anything else is a validation error, never a server error (#162).
     */
    protected function validReason(Request $request, string $message, string $field = 'reason', int $max = 200): string
    {
        $data = $request->validate([$field => ['required', 'string', "max:{$max}"]], [
            "{$field}.required" => $message,
            "{$field}.string" => $message,
            "{$field}.max" => "Keep it to {$max} characters.",
        ]);

        return trim($data[$field]);
    }
}
