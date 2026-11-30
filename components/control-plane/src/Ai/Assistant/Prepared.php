<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Ai\AiCaller;
use App\Entity\AiModel;
use App\Entity\Service;

/** Everything decided before the model is called: who asks, with which model, which data (authorised, scrubbed). Built by `Assistant::prepare()`. */
final readonly class Prepared
{
    public function __construct(
        public AiCaller $caller,
        public AiModel $model,
        public Context $context,
        public ?Service $service,
        public string $question,
        public string $locale,
        public bool $operator,
        public bool $diagnose,
        public string $purpose,
    ) {
    }
}
