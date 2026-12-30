<?php

namespace Tests\Feature\Core;

use App\Http\Requests\Core\AssigneeRequest;
use App\Http\Requests\Core\ChartRequest;
use App\Http\Requests\Core\CommentRequest;
use App\Http\Requests\Core\DashboardWidgetRequest;
use App\Http\Requests\Core\EmailTemplateRequest;
use App\Http\Requests\Core\EmailTemplateSendRequest;
use App\Http\Requests\Core\NumberCardRequest;
use App\Http\Requests\Core\TodoRequest;
use App\Services\Core\TodoService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Semua titik simpan isian editor menolak gambar dari luar aplikasi (tiket dan penawaran: `OwnImageContentTest`). */
class OwnImageSavePointsTest extends TestCase {
    private const FOREIGN = '<p><img src="https://luar.test/a.png"></p>';
    private const OWN     = '<p><img src="/files/1/preview"></p>';
    private const JSON    = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://luar.test/a.png']]]];

    /** @return iterable<string, array{class-string<FormRequest>, string, \Closure}> */
    public static function points(): iterable {
        $html = static fn (string $key) => static fn (string $value) => [$key => $value];
        yield 'komentar' => [CommentRequest::class, 'comment', $html('comment')];
        yield 'komentar json' => [CommentRequest::class, 'comment', static fn (string $value) => ['comment_json' => $value === self::FOREIGN ? self::JSON : []]];
        yield 'template surel' => [EmailTemplateRequest::class, 'body_html', $html('body_html')];
        yield 'template surel json' => [EmailTemplateRequest::class, 'body_html', static fn (string $value) => ['body_json' => $value === self::FOREIGN ? self::JSON : []]];
        yield 'todo' => [TodoRequest::class, 'description', $html('description')];
        yield 'penerima tugas' => [AssigneeRequest::class, 'description', $html('description')];
        yield 'penerima tugas tertunda' => [TodoRequest::class, 'buffered_assignees.0.description', static fn (string $value) => ['buffered_assignees' => [['description' => $value]]]];
        yield 'kirim surel' => [EmailTemplateSendRequest::class, 'body', $html('body')];
        foreach (['number card' => NumberCardRequest::class, 'chart' => ChartRequest::class] as $name => $class) {
            yield $name => [$class, 'description', static fn (string $value) => ['description' => ['html' => $value]]];
            yield $name . ' json' => [$class, 'description', static fn (string $value) => ['description' => ['json' => $value === self::FOREIGN ? self::JSON : []]]];
        }
        foreach (['teks' => null, 'label' => 'label', 'deskripsi' => 'description'] as $name => $part) {
            yield 'dashboard ' . $name => [DashboardWidgetRequest::class, 'widgets.0.config', static fn (string $value) => [
                'widgets' => [['type' => 'text', 'config' => $part === null ? ['html' => $value] : [$part => ['html' => $value]]]],
            ]];
        }
    }

    /** @param  class-string<FormRequest>  $class */
    #[DataProvider('points')]
    public function test_foreign_images_are_rejected_and_own_images_pass(string $class, string $field, \Closure $body): void {
        config(['app.url' => 'https://erp.test']);
        $rejected = function (string $value) use ($class, $field, $body): bool {
            $request = $class::create('/uji', 'POST', $body($value));
            $request->setContainer($this->app)->setRedirector($this->app['redirect']);
            try {
                $request->validateResolved();
            } catch (ValidationException $exception) {
                return \in_array(__('validation.own_image'), $exception->errors()[$field] ?? [], true);
            }

            return false;
        };

        $this->assertTrue($rejected(self::FOREIGN));
        $this->assertFalse($rejected(self::OWN));
    }

    public function test_todo_descriptions_are_checked_on_every_save_path(): void {
        $this->expectException(ValidationException::class);

        app(TodoService::class)->createForReference(['description' => self::FOREIGN]);
    }
}
