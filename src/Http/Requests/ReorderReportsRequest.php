<?php

namespace Vctrs\Plugins\VbLookerStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReorderReportsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Cap the array: without a max a caller could submit thousands of
            // ids and trigger N parallel UPDATEs. Mirrors the spreadsheets cap.
            'order' => 'present|array|max:200',
            'order.*.reportId' => 'required|uuid',
            'order.*.displayOrder' => 'required|integer|min:0',
        ];
    }
}
