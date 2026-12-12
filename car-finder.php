<?php
require_once __DIR__ . '/includes/security.php'; // keep first: session, CSRF, headers
// "Find my car" quiz: a few questions, then cars for sale ranked by how well they fit.
require_once __DIR__ . '/includes/store.php';

$db = store_db();

// ---------- Questions ----------
// Each option: value => [title, subtitle, icon]
$questions = [
    'budget' => [
        'title' => "What's your budget?",
        'hint'  => 'We\'ll focus on cars in this price range.',
        'options' => [
            'u50'  => ['Under ₵500k',      'Smart everyday cars',     'wallet'],
            '50'   => ['₵500k – ₵1M',      'Great value and comfort', 'wallet'],
            '150'  => ['₵1M – ₵2M',        'Premium and family SUVs', 'wallet'],
            '300'  => ['₵2M – ₵4M',        'Luxury choice',           'wallet'],
            '600'  => ['Over ₵4M',         'Flagship and performance', 'star'],
            'any'  => ['No fixed budget',  'Show me the best fit',   'spark'],
        ],
    ],
    'people' => [
        'title' => 'Who will usually ride in it?',
        'hint'  => 'This helps us pick the right size.',
        'options' => [
            '1-2' => ['Just me, or two of us', 'Compact or sporty',    'user'],
            '3-4' => ['A small family',        '3 to 4 people',        'users'],
            '5+'  => ['A big family or group', '5 or more people',     'users'],
        ],
    ],
    'use' => [
        'title' => 'Where will you drive most?',
        'hint'  => 'Different cars shine on different roads.',
        'options' => [
            'city'    => ['Around town',        'Traffic, short trips, parking', 'home'],
            'highway' => ['Long trips',         'Highways, travelling between cities', 'road'],
            'rough'   => ['Rough roads',        'Untarred roads, villages, rain', 'gauge'],
            'work'    => ['Work and loads',     'Carrying goods or equipment', 'box'],
        ],
    ],
    'fuel' => [
        'title' => 'Any fuel preference?',
        'hint'  => 'Pick “No preference” if you\'re not sure.',
        'options' => [
            'petrol'   => ['Petrol',        'Most common, easy to refuel', 'fuel'],
            'diesel'   => ['Diesel',        'Strong and economical on long trips', 'fuel'],
            'hybrid'   => ['Hybrid',        'Saves fuel in traffic', 'spark'],
            'electric' => ['Electric',      'No fuel at all', 'spark'],
            'any'      => ['No preference', 'Show me everything', 'check'],
        ],
    ],
    'gearbox' => [
        'title' => 'Automatic or manual?',
        'hint'  => 'Automatic is easier in traffic.',
        'options' => [
            'automatic' => ['Automatic',     'Easy, no clutch', 'gear'],
            'manual'    => ['Manual',        'More control, often cheaper', 'gear'],
            'any'       => ['Either is fine', 'No preference', 'check'],
        ],
    ],
    'condition' => [
        'title' => 'New or used?',
        'hint'  => 'Every used car is inspected by our team.',
        'options' => [
            'new'  => ['Brand new',       'Zero kilometres', 'star'],
            'used' => ['Used',            'Inspected, better value', 'shield'],
            'any'  => ['Either is fine',  'Show me both', 'check'],
        ],
    ],
];

$budgetRanges = [
    // Bands match the showroom's prices (keys kept so saved links still work)
    'u50' => [0, 500000], '50' => [500000, 1000000], '150' => [1000000, 2000000],
    '300' => [2000000, 4000000], '600' => [4000000, INF], 'any' => [0, INF],
];

// ---------- Answers (from the URL, so results can be shared) ----------
$answers = [];
foreach ($questions as $key => $q) {
    $value = $_GET[$key] ?? '';
    if (isset($q['options'][$value])) $answers[$key] = $value;
}
$answeredAll = count($answers) === count($questions);
$editing     = isset($_GET['edit']) || !$answeredAll;

// ---------- Matching ----------
// Weights add up to 100: budget 30, people 25, use 20, fuel 10, gearbox 8, condition 7.
function finder_score(array $car, array $a, array $budgetRanges): ?array {
    $score = 0;
    $reasons = [];
    $price = (float)$car['price'];
    $body = $car['body_type'];

    // Budget
    [$min, $max] = $budgetRanges[$a['budget']];
    if ($a['budget'] === 'any') {
        $score += 30;
    } elseif ($price >= $min && $price <= $max) {
        $score += 30;
        $reasons[] = 'Within your budget';
    } elseif ($price < $min) {
        $score += 24;
        $reasons[] = 'Below your budget — saves you money';
    } elseif ($price <= $max * 1.15) {
        $score += 12;
    } else {
        return null; // well over budget: leave it out
    }

    // Size for the people riding
    $sizeFit = [
        '1-2' => ['coupe' => 25, 'convertible' => 25, 'hatchback' => 22, 'sedan' => 20, 'suv' => 15, 'wagon' => 15, 'truck' => 12, 'van' => 8],
        '3-4' => ['sedan' => 25, 'suv' => 25, 'wagon' => 25, 'hatchback' => 20, 'van' => 15, 'truck' => 12, 'coupe' => 6, 'convertible' => 5],
        '5+'  => ['van' => 25, 'suv' => 20, 'wagon' => 18, 'truck' => 10, 'sedan' => 10, 'hatchback' => 6, 'coupe' => 2, 'convertible' => 2],
    ][$a['people']];
    $s = $sizeFit[$body] ?? 10;
    if ($a['people'] !== '1-2' && !empty($car['doors']) && (int)$car['doors'] < 4) $s = max(0, $s - 8);
    $score += $s;
    if ($a['people'] === '1-2' && in_array($body, ['coupe', 'convertible'], true)) $reasons[] = 'Fun, sporty pick for one or two';
    elseif ($a['people'] === '3-4' && $s >= 20) $reasons[] = 'Comfortable for a small family';
    elseif ($a['people'] === '5+' && $s >= 18) $reasons[] = 'Room for the whole group';

    // Type of driving
    $useFit = [
        'city'    => ['hatchback' => 20, 'sedan' => 17, 'suv' => 12, 'coupe' => 12, 'convertible' => 12, 'wagon' => 12, 'van' => 6, 'truck' => 4],
        'highway' => ['sedan' => 20, 'suv' => 18, 'wagon' => 18, 'coupe' => 14, 'van' => 14, 'convertible' => 12, 'hatchback' => 10, 'truck' => 10],
        'rough'   => ['suv' => 20, 'truck' => 20, 'van' => 10, 'wagon' => 8],
        'work'    => ['truck' => 20, 'van' => 20, 'suv' => 12, 'wagon' => 12],
    ][$a['use']];
    $u = $useFit[$body] ?? 4;
    if ($a['use'] === 'city' && in_array($car['fuel_type'], ['hybrid', 'electric'], true)) $u = min(20, $u + 4);
    $score += $u;
    if ($u >= 17) {
        $reasons[] = [
            'city' => 'Easy to drive and park in town', 'highway' => 'Comfortable on long trips',
            'rough' => 'Built for rough roads', 'work' => 'Practical for work and carrying loads',
        ][$a['use']];
    }

    // Fuel
    if ($a['fuel'] === 'any') {
        $score += 10;
    } elseif ($car['fuel_type'] === $a['fuel']) {
        $score += 10;
        $reasons[] = store_label($car['fuel_type']) . ', as you wanted';
    } elseif ($a['fuel'] === 'electric' && $car['fuel_type'] === 'hybrid') {
        $score += 5;
    }

    // Gearbox
    if ($a['gearbox'] === 'any') {
        $score += 8;
    } elseif ($car['transmission'] === $a['gearbox']) {
        $score += 8;
        $reasons[] = store_label($car['transmission']) . ' gearbox';
    } elseif ($a['gearbox'] === 'automatic' && $car['transmission'] === 'semi-automatic') {
        $score += 6;
    }

    // Condition
    if ($a['condition'] === 'any') {
        $score += 7;
    } elseif ($car['condition'] === $a['condition']) {
        $score += 7;
        if ($car['condition'] === 'new') $reasons[] = 'Brand new';
    } elseif ($a['condition'] === 'used' && $car['condition'] === 'refurbished') {
        $score += 5;
    }

    if ($car['condition'] !== 'new' && $car['mileage'] !== null && (int)$car['mileage'] < 30000) {
        $reasons[] = 'Low mileage (' . number_format((int)$car['mileage']) . ' km)';
    }

    return ['percent' => (int)round($score), 'reasons' => $reasons];
}

$results = [];
$totalForSale = 0;
if ($answeredAll && !$editing) {
    try {
        $cars = $db->query("
            SELECT car_id, brand, model, trim_level, year, price, mileage, `condition`, body_type, doors, transmission, fuel_type, color, created_at
            FROM cars
            WHERE status = 'available' AND approval_status = 'approved'
        ")->fetchAll(PDO::FETCH_ASSOC);
        $totalForSale = count($cars);

        foreach ($cars as $car) {
            $m = finder_score($car, $answers, $budgetRanges);
            if ($m !== null) $results[] = ['car' => $car, 'match' => $m];
        }
        usort($results, function ($x, $y) {
            return [$y['match']['percent'], (float)$x['car']['price']] <=> [$x['match']['percent'], (float)$y['car']['price']];
        });
        $results = array_slice($results, 0, 6);
    } catch (Exception $e) {
        $results = [];
    }
}
$thumbs = store_car_thumbs($db, array_map(fn($r) => $r['car']['car_id'], $results));

store_header('Find my car', 'finder');
?>

<section class="finder-hero">
    <span class="finder-badge"><?php echo store_icon('spark', 16); ?> Car finder</span>
    <h1>Find the right car for you</h1>
    <p>Answer <?php echo count($questions); ?> quick questions and we'll match you with cars from our showroom.</p>
</section>

<?php if ($editing): ?>

    <form class="quiz" method="get" action="car-finder.php" data-quiz>
        <div class="quiz-progress" aria-hidden="true">
            <div class="quiz-progress-bar" data-quiz-bar></div>
        </div>
        <div class="quiz-count" data-quiz-count></div>

        <?php $n = 0; foreach ($questions as $key => $q): $n++; ?>
            <fieldset class="quiz-step" data-step="<?php echo $n; ?>">
                <legend>
                    <span class="quiz-num">Question <?php echo $n; ?> of <?php echo count($questions); ?></span>
                    <span class="quiz-title"><?php echo store_e($q['title']); ?></span>
                </legend>
                <p class="quiz-hint"><?php echo store_e($q['hint']); ?></p>
                <div class="quiz-options">
                    <?php foreach ($q['options'] as $value => [$title, $sub, $icon]): ?>
                        <label class="quiz-option">
                            <input type="radio" name="<?php echo store_e($key); ?>" value="<?php echo store_e($value); ?>"
                                   <?php echo ($answers[$key] ?? '') === (string)$value ? 'checked' : ''; ?> required>
                            <span class="quiz-tile">
                                <span class="quiz-icon"><?php echo store_icon($icon, 22); ?></span>
                                <strong><?php echo store_e($title); ?></strong>
                                <small><?php echo store_e($sub); ?></small>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>

        <div class="quiz-nav">
            <button type="button" class="btn btn-secondary" data-quiz-back><?php echo store_icon('back', 16); ?> Back</button>
            <button type="button" class="btn btn-primary" data-quiz-next>Next <?php echo store_icon('arrow', 16); ?></button>
            <button type="submit" class="btn btn-primary" data-quiz-submit><?php echo store_icon('spark', 16); ?> Show my matches</button>
        </div>
    </form>

<?php else: ?>

    <div class="finder-answers">
        <div class="finder-answer-list">
            <?php foreach ($questions as $key => $q): ?>
                <?php
                $anyLabels = ['fuel' => 'Any fuel', 'gearbox' => 'Any gearbox', 'condition' => 'New or used'];
                $label = ($answers[$key] === 'any' && isset($anyLabels[$key])) ? $anyLabels[$key] : $q['options'][$answers[$key]][0];
                ?>
                <span class="pill"><?php echo store_e($label); ?></span>
            <?php endforeach; ?>
        </div>
        <div class="finder-actions">
            <a class="btn btn-secondary btn-sm" href="car-finder.php?<?php echo store_e(http_build_query($answers + ['edit' => 1])); ?>"><?php echo store_icon('gear', 14); ?> Change answers</a>
            <a class="btn btn-secondary btn-sm" href="car-finder.php"><?php echo store_icon('refresh', 14); ?> Start over</a>
        </div>
    </div>

    <?php if (!empty($results)): ?>
        <div class="section-head" style="margin-top:1.5rem;">
            <h2 class="section-title">Your top <?php echo count($results) === 1 ? 'match' : count($results) . ' matches'; ?></h2>
            <a href="cars.php">Browse all cars <?php echo store_icon('arrow', 15); ?></a>
        </div>
        <div class="product-grid finder-results">
            <?php foreach ($results as $i => $r): ?>
                <div class="finder-result<?php echo $i === 0 ? ' is-best' : ''; ?>">
                    <?php if ($i === 0): ?><div class="best-label"><?php echo store_icon('star', 14); ?> Best match for you</div><?php endif; ?>
                    <?php store_car_card($r['car'], $thumbs[(int)$r['car']['car_id']] ?? null, $r['match']); ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($totalForSale === 0): ?>
        <?php store_empty('car', 'No cars for sale right now', "We're restocking. Tell us what you're looking for and we'll let you know when a matching car arrives.", 'pages/contact.php', 'Tell us what you want'); ?>
    <?php else: ?>
        <?php store_empty('search', 'No close matches right now', 'Try a higher budget or choose “No preference” on a few questions. You can also tell us what you want and we\'ll look out for it.', 'car-finder.php?' . http_build_query(array_merge($answers, ['budget' => 'any', 'edit' => 1])), 'Try without a budget limit'); ?>
    <?php endif; ?>

<?php endif; ?>

<script>
(function () {
    var form = document.querySelector('[data-quiz]');
    if (!form) return;
    var steps = Array.prototype.slice.call(form.querySelectorAll('.quiz-step'));
    var bar = form.querySelector('[data-quiz-bar]');
    var count = form.querySelector('[data-quiz-count]');
    var back = form.querySelector('[data-quiz-back]');
    var next = form.querySelector('[data-quiz-next]');
    var submit = form.querySelector('[data-quiz-submit]');
    var current = 0;

    form.classList.add('is-wizard');

    function answered(i) { return !!steps[i].querySelector('input:checked'); }

    function show(i) {
        current = Math.max(0, Math.min(i, steps.length - 1));
        steps.forEach(function (s, k) { s.hidden = k !== current; });
        bar.style.width = ((current + (answered(current) ? 1 : 0)) / steps.length * 100) + '%';
        count.textContent = (current + 1) + ' / ' + steps.length;
        back.style.visibility = current === 0 ? 'hidden' : 'visible';
        var last = current === steps.length - 1;
        next.hidden = last;
        submit.hidden = !last;
        next.disabled = !answered(current);
        submit.disabled = !answered(current);
    }

    steps.forEach(function (step, i) {
        step.addEventListener('change', function () {
            show(i);
            // Move on automatically after a short pause, except on the last question
            if (i < steps.length - 1) setTimeout(function () { if (current === i) show(i + 1); }, 280);
        });
    });
    back.addEventListener('click', function () { show(current - 1); });
    next.addEventListener('click', function () { if (answered(current)) show(current + 1); });

    // When editing, start at the first unanswered question (or the first one)
    var firstOpen = steps.findIndex(function (s, i) { return !answered(i); });
    show(firstOpen === -1 ? 0 : firstOpen);
})();
</script>

<?php store_footer(); ?>
