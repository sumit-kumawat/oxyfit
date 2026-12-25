<?php
/**
 * Business categories, terminology presets, and enabled-module maps.
 * Non-destructive: existing tenants without a category default to martial_arts
 * for backward compatibility with prior Karate/OxyFit installs.
 */

function getBusinessCategoryCatalog() {
    static $catalog = null;
    if ($catalog !== null) return $catalog;

    $baseModules = [
        'dashboard', 'members', 'staff', 'attendance', 'admissions', 'enquiries',
        'memberships', 'batches', 'schedules', 'financials', 'expenses', 'payroll',
        'idcards', 'reports', 'communications', 'workflows', 'branches', 'support',
        'settings', 'applications', 'ledger', 'audit_logs', 'rbac', 'users'
    ];

    $catalog = [
        'gym_fitness' => [
            'id' => 'gym_fitness',
            'name' => 'Gym & Fitness Centre',
            'description' => 'Gyms, health clubs and general fitness centres.',
            'icon' => 'fitness_center',
            'terminology' => [
                'member' => 'Member',
                'member_plural' => 'Members',
                'member_student' => 'Member',
                'staff' => 'Trainer',
                'staff_plural' => 'Trainers',
                'instructor' => 'Trainer',
                'branch' => 'Branch',
                'branch_plural' => 'Branches',
                'class' => 'Session',
                'class_plural' => 'Sessions',
                'batch' => 'Batch',
                'level' => 'Fitness Level',
                'admission' => 'Registration',
                'exam' => 'Assessment',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_diff($baseModules, ['exams'])),
        ],
        'yoga_meditation' => [
            'id' => 'yoga_meditation',
            'name' => 'Yoga & Meditation Centre',
            'description' => 'Yoga studios, meditation centres and wellness ashrams.',
            'icon' => 'self_improvement',
            'terminology' => [
                'member' => 'Practitioner',
                'member_plural' => 'Practitioners',
                'member_student' => 'Practitioner',
                'staff' => 'Instructor',
                'staff_plural' => 'Instructors',
                'instructor' => 'Yoga Teacher',
                'branch' => 'Centre',
                'branch_plural' => 'Centres',
                'class' => 'Class',
                'class_plural' => 'Classes',
                'batch' => 'Batch',
                'level' => 'Level',
                'admission' => 'Enrolment',
                'exam' => 'Assessment',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_diff($baseModules, ['exams'])),
        ],
        'zumba_dance' => [
            'id' => 'zumba_dance',
            'name' => 'Zumba & Dance Academy',
            'description' => 'Zumba, dance fitness and performing arts academies.',
            'icon' => 'nightlife',
            'terminology' => [
                'member' => 'Dancer',
                'member_plural' => 'Dancers',
                'member_student' => 'Member (Dancer)',
                'staff' => 'Instructor',
                'staff_plural' => 'Instructors',
                'instructor' => 'Choreographer',
                'branch' => 'Studio',
                'branch_plural' => 'Studios',
                'class' => 'Class',
                'class_plural' => 'Classes',
                'batch' => 'Batch',
                'level' => 'Level',
                'admission' => 'Registration',
                'exam' => 'Showcase',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_diff($baseModules, ['exams'])),
        ],
        'martial_arts' => [
            'id' => 'martial_arts',
            'name' => 'Karate & Martial Arts Academy',
            'description' => 'Karate, taekwondo, judo, MMA and martial arts academies.',
            'icon' => 'sports_martial_arts',
            'terminology' => [
                'member' => 'Member',
                'member_plural' => 'Members',
                'member_student' => 'Member (Student)',
                'staff' => 'Instructor',
                'staff_plural' => 'Instructors',
                'instructor' => 'Sensei',
                'branch' => 'Dojo',
                'branch_plural' => 'Dojos',
                'class' => 'Session',
                'class_plural' => 'Sessions',
                'batch' => 'Batch',
                'level' => 'Belt',
                'admission' => 'Admission',
                'exam' => 'Belt Exam',
                'exam_enabled' => true,
                'mat_hours' => true
            ],
            'modules' => array_merge($baseModules, ['exams', 'certificates']),
        ],
        'cricket_academy' => [
            'id' => 'cricket_academy',
            'name' => 'Cricket Academy & Sports Club',
            'description' => 'Cricket academies and multi-sport cricket clubs.',
            'icon' => 'sports_cricket',
            'terminology' => [
                'member' => 'Player',
                'member_plural' => 'Players',
                'member_student' => 'Player (Student)',
                'staff' => 'Coach',
                'staff_plural' => 'Coaches',
                'instructor' => 'Coach',
                'branch' => 'Ground',
                'branch_plural' => 'Grounds',
                'class' => 'Practice',
                'class_plural' => 'Practices',
                'batch' => 'Batch',
                'level' => 'Level',
                'admission' => 'Registration',
                'exam' => 'Trial',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_merge(array_diff($baseModules, ['exams']), ['certificates', 'equipment'])),
        ],
        'sports_academy' => [
            'id' => 'sports_academy',
            'name' => 'Football, Basketball & Sports Academy',
            'description' => 'Football, basketball, hockey and multi-sport academies.',
            'icon' => 'sports_soccer',
            'terminology' => [
                'member' => 'Athlete',
                'member_plural' => 'Athletes',
                'member_student' => 'Athlete (Student)',
                'staff' => 'Coach',
                'staff_plural' => 'Coaches',
                'instructor' => 'Coach',
                'branch' => 'Campus',
                'branch_plural' => 'Campuses',
                'class' => 'Training',
                'class_plural' => 'Training Sessions',
                'batch' => 'Squad',
                'level' => 'Level',
                'admission' => 'Registration',
                'exam' => 'Trial',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_merge(array_diff($baseModules, ['exams']), ['certificates', 'equipment'])),
        ],
        'personal_training' => [
            'id' => 'personal_training',
            'name' => 'Personal Training & Fitness Studio',
            'description' => 'Boutique PT studios and personal training businesses.',
            'icon' => 'accessibility_new',
            'terminology' => [
                'member' => 'Client',
                'member_plural' => 'Clients',
                'member_student' => 'Client',
                'staff' => 'Trainer',
                'staff_plural' => 'Trainers',
                'instructor' => 'Personal Trainer',
                'branch' => 'Studio',
                'branch_plural' => 'Studios',
                'class' => 'Session',
                'class_plural' => 'Sessions',
                'batch' => 'Package',
                'level' => 'Program',
                'admission' => 'Onboarding',
                'exam' => 'Assessment',
                'exam_enabled' => false,
                'mat_hours' => false
            ],
            'modules' => array_values(array_diff($baseModules, ['exams', 'batches'])),
        ],
        'swimming_training' => [
            'id' => 'swimming_training',
            'name' => 'Swimming & Training Centre',
            'description' => 'Swimming pools, aquatic centres and specialised training centres.',
            'icon' => 'pool',
            'terminology' => [
                'member' => 'Swimmer',
                'member_plural' => 'Swimmers',
                'member_student' => 'Member (Swimmer)',
                'staff' => 'Coach',
                'staff_plural' => 'Coaches',
                'instructor' => 'Swim Coach',
                'branch' => 'Pool',
                'branch_plural' => 'Pools',
                'class' => 'Lesson',
                'class_plural' => 'Lessons',
                'batch' => 'Batch',
                'level' => 'Level',
                'admission' => 'Enrolment',
                'exam' => 'Level Test',
                'exam_enabled' => true,
                'mat_hours' => false
            ],
            'modules' => array_values(array_merge($baseModules, ['certificates', 'equipment'])),
        ]
    ];

    $beltLevels = ['White Belt', 'Yellow Belt', 'Orange Belt', 'Green Belt', 'Blue Belt', 'Purple Belt', 'Brown Belt', 'Black Belt'];
    $skillLevels = ['Beginner', 'Intermediate', 'Advanced'];
    $levelOptions = [
        'gym_fitness' => ['Beginner', 'Intermediate', 'Advanced', 'Athlete'],
        'personal_training' => ['General Fitness', 'Weight Loss', 'Muscle Gain', 'Rehabilitation', 'Sports Performance'],
        'swimming_training' => ['Learner', 'Beginner', 'Intermediate', 'Advanced', 'Competitive'],
        'martial_arts' => $beltLevels,
    ];
    foreach ($catalog as $id => $def) {
        $catalog[$id]['terminology']['level_options'] = $levelOptions[$id] ?? $skillLevels;
    }

    return $catalog;
}

function normalizeBusinessCategoryId($categoryId) {
    $id = strtolower(trim((string)$categoryId));
    $catalog = getBusinessCategoryCatalog();
    if ($id !== '' && isset($catalog[$id])) return $id;
    // Legacy aliases
    $aliases = [
        'karate' => 'martial_arts',
        'martial' => 'martial_arts',
        'gym' => 'gym_fitness',
        'fitness' => 'gym_fitness',
        'yoga' => 'yoga_meditation',
        'zumba' => 'zumba_dance',
        'dance' => 'zumba_dance',
        'cricket' => 'cricket_academy',
        'sports' => 'sports_academy',
        'football' => 'sports_academy',
        'pt' => 'personal_training',
        'swimming' => 'swimming_training',
        'swim' => 'swimming_training'
    ];
    if (isset($aliases[$id])) return $aliases[$id];
    return 'martial_arts';
}

function getBusinessCategoryDefinition($categoryId) {
    $id = normalizeBusinessCategoryId($categoryId);
    return getBusinessCategoryCatalog()[$id];
}

function getDefaultTerminologyForCategory($categoryId) {
    return getBusinessCategoryDefinition($categoryId)['terminology'];
}

function getDefaultModulesForCategory($categoryId) {
    $mods = getBusinessCategoryDefinition($categoryId)['modules'];
    return array_values(array_unique($mods));
}

function mergeTerminology(array $base, array $override = []) {
    foreach ($override as $k => $v) {
        if (is_bool($v) || (is_string($v) && trim($v) !== '')) {
            $base[$k] = is_string($v) ? trim($v) : $v;
        }
    }
    return $base;
}

function resolveInstitutionTerminology(?array $institution = null, ?array $config = null) {
    $categoryId = normalizeBusinessCategoryId(
        $institution['businessCategory'] ?? ($config['businessCategory'] ?? 'martial_arts')
    );
    $base = getDefaultTerminologyForCategory($categoryId);
    $fromInst = [];
    if (!empty($institution['terminologyJson'])) {
        $decoded = is_array($institution['terminologyJson'])
            ? $institution['terminologyJson']
            : json_decode((string)$institution['terminologyJson'], true);
        if (is_array($decoded)) $fromInst = $decoded;
    }
    $fromCfg = [];
    if (!empty($config['terminology']) && is_array($config['terminology'])) {
        $fromCfg = $config['terminology'];
    } elseif (!empty($config['terminologyJson'])) {
        $rawTerm = $config['terminologyJson'];
        $decoded = is_array($rawTerm) ? $rawTerm : json_decode((string)$rawTerm, true);
        if (is_array($decoded)) $fromCfg = $decoded;
    }
    return mergeTerminology(mergeTerminology($base, $fromInst), $fromCfg);
}

function resolveInstitutionEnabledModules(?array $institution = null, ?array $config = null) {
    $categoryId = normalizeBusinessCategoryId(
        $institution['businessCategory'] ?? ($config['businessCategory'] ?? 'martial_arts')
    );
    $defaults = getDefaultModulesForCategory($categoryId);
    $custom = null;
    if (!empty($institution['enabledModulesJson'])) {
        $decoded = is_array($institution['enabledModulesJson'])
            ? $institution['enabledModulesJson']
            : json_decode((string)$institution['enabledModulesJson'], true);
        if (is_array($decoded)) $custom = $decoded;
    }
    if ($custom === null && !empty($config['enabledModules'])) {
        $custom = is_array($config['enabledModules']) ? $config['enabledModules'] : json_decode((string)$config['enabledModules'], true);
    }
    if (!is_array($custom) || empty($custom)) return $defaults;
    $clean = [];
    foreach ($custom as $m) {
        $m = strtolower(trim((string)$m));
        if ($m !== '') $clean[] = $m;
    }
    return array_values(array_unique($clean));
}

function applyBusinessCategoryToInstitution(PDO $pdo, $institutionId, $categoryId, array $overrides = []) {
    $def = getBusinessCategoryDefinition($categoryId);
    $categoryId = $def['id'];
    $terminology = mergeTerminology($def['terminology'], $overrides['terminology'] ?? []);
    $modules = !empty($overrides['modules']) && is_array($overrides['modules'])
        ? array_values(array_unique($overrides['modules']))
        : $def['modules'];
    $now = date('c');
    $beltExam = !empty($terminology['exam_enabled']) ? 1 : 0;

    $stmt = $pdo->prepare("UPDATE institutions SET businessCategory = ?, terminologyJson = ?, enabledModulesJson = ?, beltExamEnabled = ?, updatedAt = ? WHERE id = ?");
    $stmt->execute([
        $categoryId,
        json_encode($terminology, JSON_UNESCAPED_UNICODE),
        json_encode(array_values($modules), JSON_UNESCAPED_UNICODE),
        $beltExam,
        $now,
        $institutionId
    ]);

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $upsert = $driver === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
    $cfgStmt = $pdo->prepare($upsert);
    $cfgStmt->execute(['businessCategory', $categoryId]);
    $cfgStmt->execute(['terminologyJson', json_encode($terminology, JSON_UNESCAPED_UNICODE)]);
    $cfgStmt->execute(['enabledModules', json_encode(array_values($modules), JSON_UNESCAPED_UNICODE)]);
    $cfgStmt->execute(['beltExamEnabled', $beltExam ? 'true' : 'false']);
    $cfgStmt->execute(['belt_exam_active', $beltExam ? '1' : '0']);

    return [
        'businessCategory' => $categoryId,
        'terminology' => $terminology,
        'enabledModules' => array_values($modules),
        'beltExamEnabled' => (bool)$beltExam
    ];
}

function getEnquiryPipelineStatuses() {
    return [
        'new' => 'New Enquiry',
        'follow_up' => 'Follow-up',
        'in_progress' => 'In Progress',
        'interested' => 'Interested',
        'converted' => 'Converted / Done',
        'lost' => 'Failed / Lost'
    ];
}

function normalizeEnquiryStatus($status) {
    $s = strtolower(trim((string)$status));
    $map = [
        'new' => 'new',
        'open' => 'new',
        'followup' => 'follow_up',
        'follow_up' => 'follow_up',
        'follow-up' => 'follow_up',
        'in_progress' => 'in_progress',
        'in-progress' => 'in_progress',
        'progress' => 'in_progress',
        'interested' => 'interested',
        'converted' => 'converted',
        'done' => 'converted',
        'won' => 'converted',
        'lost' => 'lost',
        'failed' => 'lost',
        'closed' => 'lost'
    ];
    return $map[$s] ?? 'new';
}

/**
 * First configured level (e.g. "Beginner" for gyms, "White Belt" for martial arts) for a tenant.
 */
function oxyfitDefaultMemberLevel(?PDO $db = null, $institutionId = 'inst_default') {
    static $cache = [];
    $instId = (string)($institutionId ?: 'inst_default');
    if (isset($cache[$instId])) return $cache[$instId];
    $category = '';
    try {
        if ($db) {
            $stmt = $db->prepare("SELECT businessCategory FROM institutions WHERE id = ? LIMIT 1");
            $stmt->execute([$instId]);
            $category = (string)($stmt->fetchColumn() ?: '');
            if ($category === '') {
                $cfg = $db->prepare("SELECT `value` FROM config WHERE `key` = 'businessCategory' LIMIT 1");
                $cfg->execute();
                $category = (string)($cfg->fetchColumn() ?: '');
            }
        }
    } catch (Throwable $e) {
        $category = '';
    }
    $options = getDefaultTerminologyForCategory($category)['level_options'] ?? [];
    return $cache[$instId] = (string)($options[0] ?? 'Beginner');
}

/**
 * Allowed member levels / belts for a tenant (category defaults + custom terminology).
 * Martial arts includes the extended Kyu/Dan grade list accepted by the public exam portal.
 */
function oxyfitInstitutionLevelOptions(?PDO $db = null, $institutionId = 'inst_default', $categoryId = null) {
    $instId = (string)($institutionId ?: 'inst_default');
    $institution = [];
    $category = '';
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
            $stmt->execute([$instId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $institution = $row;
                $category = (string)($row['businessCategory'] ?? '');
            }
            if ($category === '') {
                $cfg = $db->prepare("SELECT `value` FROM config WHERE `key` = 'businessCategory' LIMIT 1");
                $cfg->execute();
                $category = (string)($cfg->fetchColumn() ?: '');
            }
        } catch (Throwable $e) {}
    }
    if ($categoryId !== null && trim((string)$categoryId) !== '') {
        $category = (string)$categoryId;
    }
    $categoryNorm = normalizeBusinessCategoryId($category);
    $term = resolveInstitutionTerminology($institution ?: null, null);
    $rawOptions = $term['level_options'] ?? [];
    if (!is_array($rawOptions)) $rawOptions = [];
    $options = [];
    foreach ($rawOptions as $opt) {
        if (!is_string($opt)) continue;
        $opt = trim($opt);
        if ($opt !== '') $options[] = $opt;
    }
    $options = array_values(array_unique($options));
    if (empty($options)) {
        $options = getDefaultTerminologyForCategory($categoryNorm)['level_options'] ?? [];
    }
    if ($categoryNorm === 'martial_arts') {
        $extended = ['White Belt', 'Yellow Belt', 'Orange Belt', 'Green Belt', 'Blue Belt', 'Purple Belt', 'Brown Belt', 'Brown Belt 3rd Kyu', 'Brown Belt 2nd Kyu', 'Brown Belt 1st Kyu', 'Black Belt', 'Black Belt 1st Dan', 'Black Belt 2nd Dan'];
        foreach ($extended as $b) {
            if (!in_array($b, $options, true)) $options[] = $b;
        }
    }
    return $options;
}

/**
 * Canonicalize a level/belt string against the tenant's allowed list (case-insensitive).
 * Returns the canonical stored label, or null when it is not allowed.
 */
function oxyfitCanonicalMemberLevel(?PDO $db, $institutionId, $value) {
    $needle = trim((string)$value);
    if ($needle === '') return null;
    foreach (oxyfitInstitutionLevelOptions($db, $institutionId) as $level) {
        if (strcasecmp($level, $needle) === 0) return $level;
    }
    return null;
}
