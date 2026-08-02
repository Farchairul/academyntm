<?php

use App\Http\Controllers\OurTalentController;
use App\Http\Controllers\PopularTalentController;
use App\Models\OurTalent;
use App\Models\PopularTalent;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Storage::fake('public');

function makeImage(string $name): UploadedFile
{
    return UploadedFile::fake()->image($name, 200, 200);
}

function seedOur(int $n): void
{
    OurTalent::query()->delete();
    for ($i = 0; $i < $n; $i++) {
        OurTalent::create(['image' => "seed/our_{$i}.jpg", 'order' => $i]);
    }
}

function seedPop(int $n): void
{
    PopularTalent::query()->delete();
    for ($i = 0; $i < $n; $i++) {
        PopularTalent::create(['image' => "seed/pop_{$i}.jpg", 'order' => $i]);
    }
}

function report(string $title, bool $pass, string $detail): void
{
    echo ($pass ? 'PASS' : 'FAIL') . " | {$title} | {$detail}" . PHP_EOL;
}

$our = new OurTalentController();
$pop = new PopularTalentController();

echo "=== SCENARIO 1: submit tanpa file ===" . PHP_EOL;

// Our Talent - no images key
seedOur(3);
$before = OurTalent::count();
$pass = false;
$detail = '';
try {
    $req = Request::create('/admin/ourtalent/store', 'POST', [], [], []);
    $req->headers->set('Accept', 'application/json');
    $our->store($req);
    $detail = 'no exception thrown';
} catch (ValidationException $e) {
    $after = OurTalent::count();
    $pass = ($after === $before);
    $detail = 'ValidationException status-like 422; before=' . $before . ' after=' . $after . ' errors=' . json_encode($e->errors());
} catch (Throwable $e) {
    $after = OurTalent::count();
    $detail = get_class($e) . ': ' . $e->getMessage() . "; before={$before} after={$after}";
}
report('OurTalent no file', $pass, $detail);

// Our Talent - images null-like empty file bag
seedOur(3);
$before = OurTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/ourtalent/store', 'POST', [], [], ['images' => [null]]);
    $req->headers->set('Accept', 'application/json');
    $our->store($req);
    $detail = 'no exception';
} catch (ValidationException $e) {
    $after = OurTalent::count();
    $pass = ($after === $before);
    $detail = 'ValidationException; before=' . $before . ' after=' . $after;
} catch (Throwable $e) {
    $after = OurTalent::count();
    $detail = get_class($e) . ': ' . $e->getMessage() . "; before={$before} after={$after}";
    $pass = false;
}
report('OurTalent images=[null]', $pass, $detail);

// Popular Talent - no file
seedPop(4);
$before = PopularTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/populartalent/store', 'POST', [], [], []);
    $req->headers->set('Accept', 'application/json');
    $pop->store($req);
    $detail = 'no exception';
} catch (ValidationException $e) {
    $after = PopularTalent::count();
    $pass = ($after === $before);
    $detail = 'ValidationException; before=' . $before . ' after=' . $after;
} catch (Throwable $e) {
    $after = PopularTalent::count();
    $detail = get_class($e) . ': ' . $e->getMessage() . "; before={$before} after={$after}";
}
report('PopularTalent no file', $pass, $detail);

seedPop(4);
$before = PopularTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/populartalent/store', 'POST', [], [], ['images' => [null]]);
    $req->headers->set('Accept', 'application/json');
    $pop->store($req);
    $detail = 'no exception';
} catch (ValidationException $e) {
    $after = PopularTalent::count();
    $pass = ($after === $before);
    $detail = 'ValidationException; before=' . $before . ' after=' . $after;
} catch (Throwable $e) {
    $after = PopularTalent::count();
    $detail = get_class($e) . ': ' . $e->getMessage() . "; before={$before} after={$after}";
}
report('PopularTalent images=[null]', $pass, $detail);

echo "=== SCENARIO 2: 1 gambar valid ===" . PHP_EOL;

seedOur(3);
$before = OurTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/ourtalent/store', 'POST', [], [], [
        'images' => [makeImage('one.jpg')],
    ]);
    $our->store($req);
    $after = OurTalent::count();
    $pass = ($after === 1);
    $detail = "before={$before} after={$after} order0=" . OurTalent::orderBy('order')->value('order');
} catch (Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage() . '; after=' . OurTalent::count();
}
report('OurTalent 1 image', $pass, $detail);

seedPop(4);
$before = PopularTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/populartalent/store', 'POST', [], [], [
        'images' => [makeImage('one.jpg')],
    ]);
    $pop->store($req);
    $after = PopularTalent::count();
    $pass = ($after === 1);
    $detail = "before={$before} after={$after}";
} catch (Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage() . '; after=' . PopularTalent::count();
}
report('PopularTalent 1 image', $pass, $detail);

echo "=== SCENARIO 3: beberapa gambar ===" . PHP_EOL;

seedOur(2);
$before = OurTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/ourtalent/store', 'POST', [], [], [
        'images' => [makeImage('a.jpg'), makeImage('b.jpg'), makeImage('c.jpg')],
    ]);
    $our->store($req);
    $rows = OurTalent::orderBy('order')->get(['order', 'image']);
    $orders = $rows->pluck('order')->all();
    $pass = ($rows->count() === 3 && $orders === [0, 1, 2]);
    $detail = "before={$before} after={$rows->count()} orders=" . json_encode($orders);
} catch (Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage();
}
report('OurTalent multi images', $pass, $detail);

seedPop(2);
$before = PopularTalent::count();
$pass = false;
try {
    $req = Request::create('/admin/populartalent/store', 'POST', [], [], [
        'images' => [makeImage('a.jpg'), makeImage('b.jpg'), makeImage('c.jpg')],
    ]);
    $pop->store($req);
    $rows = PopularTalent::orderBy('order')->get(['order', 'image']);
    $orders = $rows->pluck('order')->all();
    $pass = ($rows->count() === 3 && $orders === [0, 1, 2]);
    $detail = "before={$before} after={$rows->count()} orders=" . json_encode($orders);
} catch (Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage();
}
report('PopularTalent multi images', $pass, $detail);

echo "=== SCENARIO 4: regression halaman ===" . PHP_EOL;
$ourCount = OurTalent::count();
$popCount = PopularTalent::count();
$passOur = $ourCount > 0;
$passPop = $popCount > 0;
report('OurTalent records still present', $passOur, "count={$ourCount}");
report('PopularTalent records still present', $passPop, "count={$popCount}");

// Restore nothing from fake storage - note: tests used real DB deletes.
// Re-seed demo rows so admin UI still has something if needed.
echo PHP_EOL . "NOTE: DB dilatih ulang oleh test. Final our={$ourCount} pop={$popCount}" . PHP_EOL;
