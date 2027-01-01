<?php

namespace App\Http\Requests\Helpdesk;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Rules\NotInactiveUser;
use App\Services\Core\PrintTemplate\CommentHtmlSanitizer;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Validation\Rule;

class TicketRequest extends BaseFormRequest {
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        OwnImageGuard::assert('content', $this->input('content'), $this->input('content_json'));

        $html = $this->input('content');
        if (\is_array($html)) {
            $this->merge(['content' => null]);
        } elseif (\is_string($html) && $html !== '') {
            $this->merge(['content' => app(CommentHtmlSanitizer::class)->sanitize($html)->sanitizedHTML]);
        }

        $contentJson = $this->input('content_json');
        if (\is_string($contentJson) && $contentJson !== '') {
            $contentJson = json_decode($contentJson, true);
            $this->merge(['content_json' => \is_array($contentJson) ? $contentJson : null]);
        }
        if (\is_array($contentJson)) {
            $this->merge(['content_json' => app(CommentHtmlSanitizer::class)->sanitizeEditorJson($contentJson)]);
        }
    }

    public function rules(): array {
        return [
            'type'           => ['required', 'string', 'in:bug_problem,task,question,other'],
            'priority'       => ['required', 'string', 'in:low,medium,high,critical'],
            'subject'        => ['required', 'string', 'max:255'],
            'status'         => ['required', 'string', 'in:new,in_progress,on_hold,resolved,done'],
            'progress'       => ['required', 'integer', 'min:0', 'max:100'],
            'assign_to'      => ['required', 'array'],
            'assign_to.id'   => ['required', 'string', Rule::exists('assignables', 'id')->where('type', \is_string($type = $this->input('assign_to.type')) ? $type : '')->whereNull('deleted_at'), new NotInactiveUser([$this->route('ticket')?->assign_to_id])],
            'assign_to.type' => ['required', 'string', 'in:user,role'],
            'start_date'     => ['required', 'date', ...InputBounds::DATE],
            'due_date'       => ['nullable', 'date', ...InputBounds::DATE, 'after_or_equal:start_date'],
            'end_date'       => ['nullable', 'date', ...InputBounds::DATE],
            'content'        => ['nullable', 'string'],
            'content_json'   => ['nullable', 'array'],
        ];
    }
}
