<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Text;

/**
 * The built-in English and Arabic stop words (stored normalised) plus the host's own list, which is
 * normalised on load. Instance based: no static state.
 */
final class StopWords
{
    private const ENGLISH = 'the a an and or of to in on for is are was be it this that with as at by from how what do does i you my your can we our me not no if then so about';

    private const ARABIC = 'في من على الى عن مع هذا هذه ذلك تلك التي الذي الذين او ثم ان كان ما لا هل كيف ماذا متى اين هو هي انا نحن انت كل بعد قبل عند لم لن قد اي بين حتى اذا';

    /** @var array<string, true> */
    private array $set = [];

    /**
     * @param  list<string>  $extra  normalised through the tokenizer's steps 1-5 on load
     */
    public function __construct(array $extra = [])
    {
        foreach (explode(' ', self::ENGLISH.' '.self::ARABIC) as $word) {
            $this->set[TextNormalizer::normalize($word)] = true;
        }

        foreach ($extra as $word) {
            $word = trim(TextNormalizer::normalize((string) $word));
            if ($word !== '') {
                $this->set[$word] = true;
            }
        }
    }

    public function contains(string $normalisedToken): bool
    {
        return isset($this->set[$normalisedToken]);
    }
}
