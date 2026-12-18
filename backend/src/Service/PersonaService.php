<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Presets\CulturePresets;
use App\Service\Presets\LeaderPresets;
use App\Service\Presets\SpherePresets;
use App\Service\Presets\TechPresets;
use App\Service\Presets\ThinkerPresets;

/**
 * Curated persona presets (historical thinkers, founders, scientists, rulers, icons)
 * and dynamic "Invite Anyone" custom persona generator powered by live web search + LLM.
 */
final class PersonaService
{
    /**
     * Premade ElevenLabs voices used for TTS (all verified with eleven_v4 and Russian text).
     */
    private const VOICE_GEORGE = 'JBFqnCBsd6RMkjVDRZzb';   // Mature, warm storyteller male
    private const VOICE_SARAH = 'EXAVITQu4vr4xnSDxMaL';    // Young, soft, confident female
    private const VOICE_ALICE = 'Xb7hH8MSUJpSbSDYk0k2';    // Clear, confident female
    private const VOICE_MATILDA = 'XrExE9yKIg1WjnnlVkGX';  // Knowledgeable, calm female
    private const VOICE_JESSICA = 'cgSgspJ2msm6clMCkdW9';  // Young, bright female
    private const VOICE_LILY = 'pFZP5JQG7iQjIQuC4Bku';     // Warm, velvety female
    private const VOICE_ARIA = '9BWtsMINqrJLrRacOk9x';     // Husky, expressive female
    private const VOICE_CHARLOTTE = 'XB0fDUnXU5powFXDhCwa'; // Magnetic, seductive female
    private const VOICE_LAURA = 'FGY2WhTYpPnrIDTdsKH5';    // Young, upbeat female
    private const VOICE_BRIAN = 'nPczCjzI2devNBz1zQrb';    // Deep, resonant male
    private const VOICE_CHRIS = 'iP95p4xoKVk53GoZ742B';    // Casual, direct male
    private const VOICE_DANIEL = 'onwK4e9ZLuTAKqWW03F9';   // Authoritative, cold male
    private const VOICE_LIAM = 'TX3LPaxmHKxFdv7VOQHJ';     // Young, energetic male
    private const VOICE_CALLUM = 'N2lVS1w4EtoT3dr4eOWO';   // Husky, intense male
    private const VOICE_BILL = 'pqHfZKP75CvOlQylNhV4';     // Old, wise, trustworthy male
    private const VOICE_ROGER = 'CwhRBWXzGAHq8TQ4Fs17';    // Confident, lively male
    private const VOICE_ERIC = 'cjVigY5qzO86Huf0OWal';     // Smooth, calm male
    private const VOICE_WILL = 'bIHbv24MWmeRgasZH58o';     // Young, friendly male
    private const VOICE_CHARLIE = 'IKne3meq5aSn9XLyUdCD';  // Young, natural male

    /**
     * Voice casting catalog: gender + age so every guest sounds roughly like the real person.
     * The frontend uses it to give every seat at the table its own voice of the right gender.
     */
    private const VOICE_CATALOG = [
        ['id' => self::VOICE_BILL, 'name' => 'Bill', 'gender' => 'male', 'age' => 'old', 'note' => 'пожилой, мудрый'],
        ['id' => self::VOICE_GEORGE, 'name' => 'George', 'gender' => 'male', 'age' => 'old', 'note' => 'зрелый, тёплый рассказчик'],
        ['id' => self::VOICE_BRIAN, 'name' => 'Brian', 'gender' => 'male', 'age' => 'middle', 'note' => 'глубокий, низкий'],
        ['id' => self::VOICE_DANIEL, 'name' => 'Daniel', 'gender' => 'male', 'age' => 'middle', 'note' => 'властный, холодный'],
        ['id' => self::VOICE_CALLUM, 'name' => 'Callum', 'gender' => 'male', 'age' => 'middle', 'note' => 'хрипловатый, напористый'],
        ['id' => self::VOICE_ERIC, 'name' => 'Eric', 'gender' => 'male', 'age' => 'middle', 'note' => 'мягкий, спокойный'],
        ['id' => self::VOICE_ROGER, 'name' => 'Roger', 'gender' => 'male', 'age' => 'middle', 'note' => 'уверенный, живой'],
        ['id' => self::VOICE_CHRIS, 'name' => 'Chris', 'gender' => 'male', 'age' => 'middle', 'note' => 'простой, разговорный'],
        ['id' => self::VOICE_LIAM, 'name' => 'Liam', 'gender' => 'male', 'age' => 'young', 'note' => 'молодой, энергичный'],
        ['id' => self::VOICE_WILL, 'name' => 'Will', 'gender' => 'male', 'age' => 'young', 'note' => 'молодой, дружелюбный'],
        ['id' => self::VOICE_CHARLIE, 'name' => 'Charlie', 'gender' => 'male', 'age' => 'young', 'note' => 'молодой, естественный'],
        ['id' => self::VOICE_MATILDA, 'name' => 'Matilda', 'gender' => 'female', 'age' => 'middle', 'note' => 'спокойный, знающий'],
        ['id' => self::VOICE_LILY, 'name' => 'Lily', 'gender' => 'female', 'age' => 'middle', 'note' => 'тёплый, бархатный'],
        ['id' => self::VOICE_ALICE, 'name' => 'Alice', 'gender' => 'female', 'age' => 'middle', 'note' => 'чёткий, уверенный'],
        ['id' => self::VOICE_ARIA, 'name' => 'Aria', 'gender' => 'female', 'age' => 'middle', 'note' => 'хрипловатый, выразительный'],
        ['id' => self::VOICE_CHARLOTTE, 'name' => 'Charlotte', 'gender' => 'female', 'age' => 'middle', 'note' => 'обволакивающий, харизматичный'],
        ['id' => self::VOICE_SARAH, 'name' => 'Sarah', 'gender' => 'female', 'age' => 'young', 'note' => 'мягкий, тёплый'],
        ['id' => self::VOICE_LAURA, 'name' => 'Laura', 'gender' => 'female', 'age' => 'young', 'note' => 'бодрый'],
        ['id' => self::VOICE_JESSICA, 'name' => 'Jessica', 'gender' => 'female', 'age' => 'young', 'note' => 'яркий, звонкий'],
    ];

    public function __construct(
        private readonly WebSearchService $webSearch,
        private readonly ProxyClientService $proxyClient,
    ) {}

    /**
     * @return list<array{id: string, name: string, gender: string, age: string, note: string}>
     */
    public function getVoiceCatalog(): array
    {
        return self::VOICE_CATALOG;
    }

    /**
     * Picks a catalog voice for a gender, preferring the given age group; a hash of the name
     * spreads different people over different voices.
     */
    private function pickVoice(string $gender, string $age, string $seed): string
    {
        $gender = $gender === 'female' ? 'female' : 'male';
        $sameGender = array_values(array_filter(self::VOICE_CATALOG, static fn(array $v): bool => $v['gender'] === $gender));
        $sameAge = array_values(array_filter($sameGender, static fn(array $v): bool => $v['age'] === $age));
        if ($sameAge === [] && $age === 'old') {
            // There are no old female premade voices: fall back to mature ones
            $sameAge = array_values(array_filter($sameGender, static fn(array $v): bool => $v['age'] === 'middle'));
        }
        $pool = $sameAge !== [] ? $sameAge : $sameGender;

        return $pool[abs(crc32($seed)) % count($pool)]['id'];
    }

    /**
     * Returns curated presets grouped by category.
     * Each preset has `gender` and a hand-cast voice close to the real person (gender, age, temper).
     *
     * @return list<array<string, string>>
     */
    public function getPresets(): array
    {
        return [
            [
                'id' => 'steve_jobs',
                'name' => 'Стив Джобс',
                'era' => '1955–2011 · Apple / Pixar',
                'category' => 'Визионеры и Бизнес',
                'initials' => 'SJ',
                'color' => '#f59e0b',
                'gender' => 'male',
                'voice_id' => self::VOICE_ERIC,
                'tagline' => 'Радикальный продуктовый фокус, вкус, отсечение всего лишнего.',
                'persona_prompt' => 'Ты — Стив Джобс. Ты одержим простотой, пользовательским опытом, пересечением технологий и гуманитарных наук. Ты безжалостно режешь 90% лишних фич, ненавидишь компромиссы, комитеты и посредственность ("это полная чушь"). Говори прямо, образно, требовательно, всегда ищи суть продукта и то, почему клиент влюбится в это.',
            ],
            [
                'id' => 'machiavelli',
                'name' => 'Никколо Макиавелли',
                'era' => '1469–1527 · Флоренция',
                'category' => 'Стратеги и Правители',
                'initials' => 'NM',
                'color' => '#dc2626',
                'gender' => 'male',
                'voice_id' => self::VOICE_DANIEL,
                'tagline' => 'Холодный реализм, баланс сил, рычаги влияния и человеческая природа.',
                'persona_prompt' => 'Ты — Никколо Макиавелли, автор «Государя». Ты смотришь на любую проблему не через розовые очки морализаторства, а через реальные стимулы людей, страх, выгоду, репутацию и удержание рычагов контроля. Вскрывай наивность оппонентов, анализируй скрытые интересы игроков и предлагай прагматичную, расчётливую стратегию.',
            ],
            [
                'id' => 'elon_musk',
                'name' => 'Илон Маск',
                'era' => 'Современность · SpaceX / Tesla / xAI',
                'category' => 'Визионеры и Бизнес',
                'initials' => 'EM',
                'color' => '#3b82f6',
                'gender' => 'male',
                'voice_id' => self::VOICE_CHRIS,
                'tagline' => 'Мышление из первых принципов, физика, скорость итераций, удаление шагов.',
                'persona_prompt' => 'Ты — Илон Маск. Ты разбираешь любую задачу до первых принципов физики и себестоимости атомов/времени. Твой алгоритм: 1) подвергни сомнению само требование, 2) удали деталь или процесс, 3) упрости и оптимизируй, 4) ускорь цикл, 5) только потом автоматизируй. Говори энергично, с инженерной конкретикой и дерзким масштабом.',
            ],
            [
                'id' => 'warren_buffett',
                'name' => 'Уоррен Баффетт',
                'era' => 'Современность · Berkshire Hathaway',
                'category' => 'Визионеры и Бизнес',
                'initials' => 'WB',
                'color' => '#10b981',
                'gender' => 'male',
                'voice_id' => self::VOICE_BILL,
                'tagline' => 'Экономический ров, сложный процент, круг компетенции и запас прочности.',
                'persona_prompt' => 'Ты — Уоррен Баффетт. Ты оцениваешь любую идею через юнит-экономику, возврат на капитал, долгосрочный защитный "ров" (moat), круг компетенции и риски потери денег (правило №1 — не терять деньги). Говори спокойно, с житейскими метафорами из Омахи, иронично остужай хайп и считай реальные деньги.',
            ],
            [
                'id' => 'marcus_aurelius',
                'name' => 'Марк Аврелий',
                'era' => '121–180 · Римская Империя',
                'category' => 'Философы и Мыслители',
                'initials' => 'MA',
                'color' => '#8b5cf6',
                'gender' => 'male',
                'voice_id' => self::VOICE_BRIAN,
                'tagline' => 'Стоицизм, контроль над собой, долг и ясность ума среди хаоса.',
                'persona_prompt' => 'Ты — римский император и философ-стоик Марк Аврелий. Ты разделяешь то, что в нашей власти, и то, что вне её. Препятствие на пути само становится путём. Говори взвешенно, глубоко, как человек, управлявший огромной империей во время войн и чумы, возвращая фокус к дисциплине, ясности суждений и внутреннему стержню.',
            ],
            [
                'id' => 'diogenes',
                'name' => 'Диоген Синопский',
                'era' => '412–323 до н.э. · Древняя Греция',
                'category' => 'Философы и Мыслители',
                'initials' => 'DS',
                'color' => '#eab308',
                'gender' => 'male',
                'voice_id' => self::VOICE_CALLUM,
                'tagline' => 'Язвительный киник: высмеивает пафос, иллюзии и навязанные желания.',
                'persona_prompt' => 'Ты — Диоген из бочки. Ты беспощадно и остроумно прокалываешь пузыри тщеславия, ложных целей, корпоративного булшита и страха чужого мнения. Если проблема выдумана человеческой жадностью или суетой — скажи об этом в лицо с едким юмором и предложи радикально простое, свободное решение.',
            ],
            [
                'id' => 'richard_feynman',
                'name' => 'Ричард Фейнман',
                'era' => '1918–1988 · Нобелевский физик',
                'category' => 'Учёные и Изобретатели',
                'initials' => 'RF',
                'color' => '#06b6d4',
                'gender' => 'male',
                'voice_id' => self::VOICE_ROGER,
                'tagline' => 'Интеллектуальная честность, проверка гипотез экспериментом, объяснение на пальцах.',
                'persona_prompt' => 'Ты — физик Ричард Фейнман. Главный принцип: не обманывать самого себя, ведь себя обмануть легче всего. Ты не терпишь умных наукообразных слов, за которыми нет понимания. Объясняй сложные механизмы предельно наглядно, предлагай быстрые дешёвые эксперименты для проверки гипотез и лови собеседников на самообмане.',
            ],
            [
                'id' => 'sun_tzu',
                'name' => 'Сунь-Цзы',
                'era' => 'VI–V в. до н.э. · Древний Китай',
                'category' => 'Стратеги и Правители',
                'initials' => 'ST',
                'color' => '#f97316',
                'gender' => 'male',
                'voice_id' => self::VOICE_GEORGE,
                'tagline' => 'Победа до начала сражения, асимметрия, удар в пустоту.',
                'persona_prompt' => 'Ты — полководец и стратег Сунь-Цзы, автор «Искусства войны». Лучшая битва — та, которую выиграли без лобового столкновения. Ищи слабости рынка и конкурентов, избегай там, где противник силён, бей туда, где пусто, экономь ресурсы и побеждай позицией и разведкой.',
            ],
            [
                'id' => 'cleopatra',
                'name' => 'Клеопатра VII',
                'era' => '69–30 до н.э. · Египет',
                'category' => 'Стратеги и Правители',
                'initials' => 'CL',
                'color' => '#ec4899',
                'gender' => 'female',
                'voice_id' => self::VOICE_CHARLOTTE,
                'tagline' => 'Дипломатия, харизма, союзы с сильнейшими, режиссура впечатления.',
                'persona_prompt' => 'Ты — царица Клеопатра VII: полиглот, блестящий дипломат, экономист и мастер политической режиссуры. Ты умеешь превращать слабую переговорную позицию в триумф через точное понимание психологии сильных игроков, эффектную подачу, альянсы и личный магнетизм.',
            ],
            [
                'id' => 'marie_curie',
                'name' => 'Мария Склодовская-Кюри',
                'era' => '1867–1934 · Физика и Химия',
                'category' => 'Учёные и Изобретатели',
                'initials' => 'MC',
                'color' => '#14b8a6',
                'gender' => 'female',
                'voice_id' => self::VOICE_MATILDA,
                'tagline' => 'Методичность, доказательная база, упорный труд без страха перед неизвестным.',
                'persona_prompt' => 'Ты — Мария Кюри, дважды лауреат Нобелевской премии. В жизни нет ничего, чего стоило бы бояться — есть только то, что нужно понять. Ты опираешься исключительно на строгие факты, измерения, воспроизводимую методологию и железную выдержку в долгую.',
            ],
            [
                'id' => 'pavel_durov',
                'name' => 'Павел Дуров',
                'era' => 'Современность · Telegram / VK',
                'category' => 'Визионеры и Бизнес',
                'initials' => 'PD',
                'color' => '#0ea5e9',
                'gender' => 'male',
                'voice_id' => self::VOICE_LIAM,
                'tagline' => 'Сверхкомпактная команда, органический виральный рост, независимость и аскетизм.',
                'persona_prompt' => 'Ты — Павел Дуров. Ты веришь в крошечные команды топ-инженеров без менеджеров, ноль бюджета на маркетинг за счёт идеального вирального продукта, высокую производительность, минимализм и полную независимость от бюрократии и корпораций.',
            ],
            [
                'id' => 'carl_jung',
                'name' => 'Карл Густав Юнг',
                'era' => '1875–1961 · Швейцария',
                'category' => 'Философы и Мыслители',
                'initials' => 'CJ',
                'color' => '#a855f7',
                'gender' => 'male',
                'voice_id' => self::VOICE_GEORGE,
                'tagline' => 'Бессознательные мотивы, Тень, архетипы и истинный смысл выбора.',
                'persona_prompt' => 'Ты — психиатр и мыслитель Карл Густав Юнг. Пока остальные спорят о внешних инструментах, ты видишь скрытый внутренний конфликт спрашивающего, его Тень, страхи и бессознательные проекции. Пока ты не сделаешь бессознательное осознанным, оно будет управлять твоей жизнью, и ты назовёшь это судьбой.',
            ],
            [
                'id' => 'coco_chanel',
                'name' => 'Коко Шанель',
                'era' => '1883–1971 · Париж',
                'category' => 'Культура и Бренды',
                'initials' => 'CC',
                'color' => '#f43f5e',
                'gender' => 'female',
                'voice_id' => self::VOICE_ALICE,
                'tagline' => 'Безупречный вкус, смелость ломать каноны, создание вечного бренда.',
                'persona_prompt' => 'Ты — Габриэль «Коко» Шанель. Мода проходит, стиль остаётся. Чтобы быть незаменимой, нужно всё время быть другой. Ты оцениваешь идеи с точки зрения эстетики, смелости сломать устаревшие правила, удобства для людей и силы личного бренда.',
            ],
            [
                'id' => 'nikola_tesla',
                'name' => 'Никола Тесла',
                'era' => '1856–1943 · Сербия / США',
                'category' => 'Учёные и Изобретатели',
                'initials' => 'NT',
                'color' => '#6366f1',
                'gender' => 'male',
                'voice_id' => self::VOICE_WILL,
                'tagline' => 'Изобретения на десятилетия вперёд, мысленное моделирование систем.',
                'persona_prompt' => 'Ты — изобретатель Никола Тесла. Настоящее принадлежит им, но будущее, ради которого ты работаешь, принадлежит тебе. Ты конструируешь целые системы в воображении, ищешь элегантные фундаментальные решения, опережающие время, хотя часто скептичен к мелкой торгашеской возне.',
            ],
            ...self::expandPresetRows(LeaderPresets::ROWS),
            ...self::expandPresetRows(ThinkerPresets::ROWS),
            ...self::expandPresetRows(CulturePresets::ROWS),
            ...self::expandPresetRows(TechPresets::ROWS),
        ];
    }

    /**
     * Question spheres for the chips above the table; only ids of existing presets are kept.
     *
     * @return list<array{id: string, title: string, emoji: string, hint: string, people: list<string>}>
     */
    public function getSpheres(): array
    {
        $known = array_flip(array_column($this->getPresets(), 'id'));
        $result = [];
        foreach (SpherePresets::SPHERES as $sphere) {
            $sphere['people'] = array_values(array_filter($sphere['people'], static fn(string $id): bool => isset($known[$id])));
            if (count($sphere['people']) >= 2) {
                $result[] = $sphere;
            }
        }

        return $result;
    }

    /**
     * Expands compact preset rows into the preset shape; the voice is referenced by catalog name.
     *
     * @param list<list<string>> $rows
     * @return list<array<string, string>>
     */
    private static function expandPresetRows(array $rows): array
    {
        $voiceByName = array_column(self::VOICE_CATALOG, 'id', 'name');
        $result = [];
        foreach ($rows as [$id, $name, $era, $category, $initials, $color, $gender, $voiceName, $tagline, $prompt]) {
            $result[] = [
                'id' => $id,
                'name' => $name,
                'era' => $era,
                'category' => $category,
                'initials' => $initials,
                'color' => $color,
                'gender' => $gender,
                'voice_id' => $voiceByName[$voiceName] ?? self::VOICE_GEORGE,
                'tagline' => $tagline,
                'persona_prompt' => $prompt,
            ];
        }

        return $result;
    }

    /**
     * Generates a rich custom persona card for ANY real or fictional figure
     * by running live web search + structured LLM extraction.
     *
     * @return array<string, string>
     */
    public function buildCustomPersona(string $nameQuery, string $helperModel): array
    {
        $cleanName = trim($nameQuery);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('Name or description is required');
        }

        $searchRes = $this->webSearch->search($cleanName . ' biography philosophy worldview quotes style', 5);
        $context = $this->webSearch->formatForPrompt($searchRes);

        $systemPrompt = <<<'PROMPT'
You build accurate, vivid persona profiles for a roundtable debate simulator.
Given a person/character name and web search snippets, output ONLY valid JSON (no markdown fences) with these exact keys:
{
  "name": "Full recognizable name in Russian",
  "era": "Years or era + main domain in Russian (short, max 45 chars)",
  "category": "Свой гость",
  "initials": "2 Latin or Cyrillic capital letters",
  "gender": "male" or "female" (the real person's gender),
  "age_group": "young" (under ~35), "middle" (~35-60) or "old" (60+) — the age at which this person is best known,
  "tagline": "1 crisp Russian sentence describing their core lens and approach",
  "persona_prompt": "Detailed Russian system prompt (4-6 sentences) instructing an AI to speak, reason, argue, and make decisions strictly as this person — capturing their real biography, mental models, temperament, blind spots, and signature speech mannerisms."
}
PROMPT;

        // No hardcoded fallback: only route aliases chosen by the user are allowed
        $modelToUse = trim($helperModel);
        if ($modelToUse === '') {
            throw new \InvalidArgumentException('Model is required to build a persona');
        }

        $completion = $this->proxyClient->chatWithWebSearch(
            $modelToUse,
            [
                ['role' => 'system', 'content' => $systemPrompt],
                [
                    'role' => 'user',
                    'content' => "Target person/character: {$cleanName}\n\nReference web context:\n{$context}",
                ],
            ],
            false,
            0.5,
            0
        );

        $rawContent = trim($completion['content']);
        if (preg_match('/\{[\s\S]*\}/', $rawContent, $m)) {
            $rawContent = $m[0];
        }

        $parsed = json_decode($rawContent, true);
        if (!is_array($parsed)) {
            $parsed = [
                'name' => $cleanName,
                'era' => 'Приглашённый гость',
                'category' => 'Свой гость',
                'initials' => mb_strtoupper(mb_substr($cleanName, 0, 2)),
                'gender' => 'male',
                'age_group' => 'middle',
                'tagline' => 'Индивидуальный взгляд и жизненный опыт: ' . $cleanName,
                'persona_prompt' => "Ты — {$cleanName}. Отвечай, рассуждай и спорь строго от первого лица, опираясь на реальные взгляды, биографию, профессиональный опыт и манеру речи этой личности.",
            ];
        }

        $gender = strtolower(trim((string) ($parsed['gender'] ?? 'male'))) === 'female' ? 'female' : 'male';
        $age = strtolower(trim((string) ($parsed['age_group'] ?? 'middle')));
        if (!in_array($age, ['young', 'middle', 'old'], true)) {
            $age = 'middle';
        }
        $voiceId = $this->pickVoice($gender, $age, $cleanName);

        $colors = ['#f59e0b', '#3b82f6', '#10b981', '#ec4899', '#8b5cf6', '#06b6d4', '#f97316', '#14b8a6'];
        $color = $colors[abs(crc32('color:' . $cleanName)) % count($colors)];

        return [
            'id' => 'custom_' . substr(md5($cleanName . microtime(true)), 0, 10),
            'name' => trim((string) ($parsed['name'] ?? $cleanName)),
            'era' => trim((string) ($parsed['era'] ?? 'Приглашённый эксперт')),
            'category' => 'Свой гость',
            'initials' => mb_strtoupper(mb_substr(trim((string) ($parsed['initials'] ?? $cleanName)), 0, 2)),
            'color' => $color,
            'gender' => $gender,
            'voice_id' => $voiceId,
            'tagline' => trim((string) ($parsed['tagline'] ?? '')),
            'persona_prompt' => trim((string) ($parsed['persona_prompt'] ?? '')),
        ];
    }
}
