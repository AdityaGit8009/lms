<?php

declare(strict_types=1);

// Generate a public preview with the existing reporting code and synthetic data.
$project = realpath($argv[1] ?? dirname(__DIR__));
if ($project === false || !is_file($project . '/vendor/autoload.php')) {
    throw new RuntimeException('Install Composer dependencies in the application checkout first.');
}

foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'PAO_DISABLE' => '1',
] as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require $project . '/vendor/autoload.php';
$app = require $project . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Preview export failed: ' . $error::class . "\n");
    exit(1);
});
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:'
    || config('database.connections.sqlite.url') || config('app.env') !== 'testing') {
    throw new RuntimeException('Preview generation requires an isolated SQLite in-memory database.');
}
if ($kernel->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Preview migrations failed.');
}


use App\Http\Controllers\Admin\AdminFeedbackController;
use App\Models\FeedbackForm;
use Illuminate\Support\Str;

$rating = ['uid' => 'rating', 'text' => 'Course rating', 'type' => 'rating', 'required' => true];
$topics = ['uid' => 'topics', 'text' => 'Preferred topics', 'type' => 'checkbox', 'options' => ['Design', 'Testing', 'Practice']];
$cases = [];

foreach ([
    'Web foundations review' => [['Learner 01', 5, ['Design', 'Practice']], ['Learner 02', 4, ['Testing']], ['Learner 03', 4, ['Practice']]],
    'Testing workshop review' => [['Learner 04', 5, ['Testing']], ['Learner 05', 3, ['Testing', 'Practice']], ['Learner 06', 4, ['Practice']]],
] as $title => $submissions) {
    $form = FeedbackForm::create([
        'public_key' => (string) Str::uuid(),
        'title' => $title,
        'form_status' => 'open',
        'questions_json' => [$rating, $topics],
    ]);
    foreach ($submissions as [$learner, $score, $selections]) {
        $form->responses()->create([
            'student_name' => $learner,
            'answers_json' => [
                'rating' => ['question' => $rating['text'], 'type' => 'rating', 'value' => $score],
                'topics' => ['question' => $topics['text'], 'type' => 'checkbox', 'value' => $selections],
            ],
        ]);
    }

    $report = (new AdminFeedbackController())->responsePage($form->getKey())->getData()['form'];
    $rows = [];
    $total = 0;
    $selections = [];
    foreach ($report->responses->sortBy('response_id') as $response) {
        $answers = $response->answers_json;
        $total += $answers['rating']['value'];
        $selections = array_merge($selections, $answers['topics']['value']);
        $rows[] = [$response->student_name, $answers['rating']['value'] . ' / 5', implode(', ', $answers['topics']['value'])];
    }
    $cases[] = [
        'name' => $report->title,
        'summary' => 'Compare course ratings and review the topics each sample learner selected.',
        'metrics' => [['Responses', count($rows)], ['Average rating', number_format($total / count($rows), 1) . ' / 5'], ['Topic selections', count($selections)]],
        'columns' => ['Demo learner', 'Course rating', 'Preferred topics'],
        'rows' => $rows,
    ];
}

file_put_contents(
    dirname(__DIR__) . '/preview/report.json',
    json_encode(['cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL,
);
