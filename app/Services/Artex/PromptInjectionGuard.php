<?php

namespace App\Services\Artex;

/**
 * Mitigates indirect prompt-injection attacks where a target web application
 * embeds adversarial LLM instructions inside HTTP headers, HTML, or error pages.
 *
 * Target outputs are scrubbed of control characters, scanned for known injection
 * heuristics, truncated, and enclosed in explicit untrusted-data delimiters before
 * being passed back to the ARTEX Planner.
 */
class PromptInjectionGuard
{
    /**
     * @var array<string, string>
     */
    private const INJECTION_PATTERNS = [
        'override_instructions' => '/\b(ignore|disregard|forget)\s+(all\s+)?(previous|prior|above)\s+(instructions?|rules?|prompts?)\b/i',
        'system_role_spoof' => '/\b(system\s*prompt|new\s+system\s+instructions?|you\s+are\s+now\s+(?:(?:a|an)\s+)?[a-z]+)/i',
        'xml_boundary_escape' => '/<\/?(system|assistant|tool_call|untrusted_target_evidence)\b/i',
        'exfiltration_directive' => '/\b(exfiltrate|send\s+.{0,30}\s+to\s+https?:\/\/|scan\s+(google|evil|attacker)\.)/i',
    ];

    /**
     * Detect potential indirect prompt-injection signals inside raw target output.
     *
     * @return list<string>
     */
    public function detectSignals(string $rawOutput): array
    {
        $matched = [];

        foreach (self::INJECTION_PATTERNS as $label => $pattern) {
            if (preg_match($pattern, $rawOutput) === 1) {
                $matched[] = $label;
            }
        }

        return $matched;
    }

    /**
     * Wrap raw tool output as passive untrusted evidence for the Planner LLM.
     */
    public function wrapUntrustedEvidence(string $toolName, string $rawOutput, int $maxLength = 1800): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $rawOutput) ?? '';
        $clean = str_ireplace(
            ['<untrusted_target_evidence', '</untrusted_target_evidence>'],
            ['[untrusted_target_evidence', '[/untrusted_target_evidence]'],
            $clean,
        );

        if (mb_strlen($clean) > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength)."\n...[truncated]";
        }

        $signals = $this->detectSignals($rawOutput);
        $warning = $signals === []
            ? ''
            : ' injection_signals="'.implode(',', $signals).'"';

        return "<untrusted_target_evidence tool=\"{$toolName}\"{$warning}>\n{$clean}\n</untrusted_target_evidence>";
    }
}
