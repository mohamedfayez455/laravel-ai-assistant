<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Knowledge\Exceptions\PartitionRefused;
use MohamedFayez\AiAssistant\Knowledge\Index\PartitionWriter;
use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use MohamedFayez\AiAssistant\Tests\Concerns\BuildsKnowledgePartitions;
use PHPUnit\Framework\TestCase;

final class PartitionIoTest extends TestCase
{
    use BuildsKnowledgePartitions;

    private const KEY = 'base64:test-application-key-0123456789';

    private function docs(): array
    {
        return [
            $this->doc('b/two.md', ['Refund policy for orders', 'Second chunk about shipping'], ['users'], null, ['billing']),
            $this->doc('a/one.md', ['Plans and pricing'], ['public', 'ability:view-staff-docs']),
        ];
    }

    private function refusal(string $bytes, string $name = 'shared', ?string $tenant = null, ?string $key = self::KEY, string $fingerprint = 'fp'): PartitionRefused
    {
        try {
            $this->reader($key, $fingerprint)->read($bytes, $name, $tenant);
        } catch (PartitionRefused $e) {
            return $e;
        }

        self::fail('Expected the partition to be refused.');
    }

    /**
     * Replace one header field and keep the file otherwise intact (the attacker cannot re-sign).
     */
    private function withHeader(string $bytes, string $field, mixed $value): string
    {
        $newline = strpos($bytes, "\n");
        $header = json_decode(substr($bytes, 0, $newline), true);
        $header[$field] = $value;

        return json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n".substr($bytes, $newline + 1);
    }

    public function test_round_trip(): void
    {
        $partition = $this->partition($this->docs(), null, self::KEY);

        // Re-read with the key: partition() above used the same key for writer and reader.
        self::assertSame('shared', $partition->name());
        self::assertNull($partition->tenant());
        self::assertSame(['a/one.md', 'b/two.md'], array_column($partition->documents(), 'path'));
        self::assertSame(3, $partition->chunkCount());
        self::assertSame(['public', 'ability:view-staff-docs'], $partition->documents()[0]['audience']);
        self::assertSame('Second chunk about shipping', $partition->chunk(2)['text']);
        self::assertSame([[1, 1]], $partition->postings('refund'));
        self::assertSame([], $partition->postings('absent'));
        self::assertSame('input-fp', $partition->inputFingerprint());
        self::assertSame(['documents' => 2, 'chunks' => 3, 'terms' => $partition->termCount(), 'bytes' => 200], $partition->header()['counts']);
    }

    public function test_header_is_one_json_line_followed_by_the_body(): void
    {
        $bytes = $this->bytes($this->docs(), 'acme', self::KEY);
        [$header, $body] = explode("\n", $bytes, 2);
        $header = json_decode($header, true);

        self::assertSame('ai-assistant-knowledge', $header['format']);
        self::assertSame(1, $header['schema_version']);
        self::assertSame('kb-tok-1', $header['tokenizer']);
        self::assertSame('md-1', $header['chunker']);
        self::assertSame('acme', $header['tenant']);
        self::assertSame(TenantKey::partitionName('acme'), $header['partition']);
        self::assertSame('hmac-sha256', $header['hash_algo']);
        self::assertSame(hash('sha256', $body), $header['body_sha256']);
        self::assertStringNotContainsString("\n", $body);
    }

    public function test_numeric_terms_survive_a_round_trip(): void
    {
        $document = $this->doc('n.md', ['2024 0 1 10 007 and 2024 again', 'zero 1']);
        $partition = $this->partition([$document]);

        // PHP turns numeric-string array keys into integers: terms must still be stored as strings.
        [, $body] = explode("\n", $this->bytes([$document]), 2);
        $decoded = json_decode($body, true);
        foreach ($decoded['terms'] as $pair) {
            self::assertIsString($pair[0]);
        }

        self::assertSame([[0, 2]], $partition->postings('2024'));
        self::assertSame([[0, 1]], $partition->postings('007'));
        self::assertSame([[0, 1]], $partition->postings('10'));
        self::assertSame([[0, 1], [1, 1]], $this->partition([$this->doc('n.md', ['11 22', '11'])])->postings('11'));
        self::assertGreaterThan(0, $partition->termCount());
    }

    public function test_numeric_terms_are_stored_as_json_strings_in_pairs(): void
    {
        $writer = $this->writer();
        $bytes = $writer->build(null, [$this->doc('n.md', ['100 200 300'])], 'f', 'now');
        [, $body] = explode("\n", $bytes, 2);
        $terms = json_decode($body, true)['terms'];

        self::assertSame([['100', [[0, 1]]], ['200', [[0, 1]]], ['300', [[0, 1]]]], $terms);
        self::assertStringContainsString('"terms":[["100",[[0,1]]]', $body);
    }

    public function test_the_reader_keeps_single_digit_numeric_terms_as_strings(): void
    {
        // The tokenizer drops one-character tokens, but the format must still be safe for "0" and "1".
        $body = '{"documents":[{"id":"x","path":"a.md","title":"A","tags":[],"audience":["public"],"sha256":"s","bytes":1,"first_chunk":0,"chunk_count":1,"length_sum":3}],'
            .'"chunks":[{"doc":0,"ord":0,"heading":"A","text":"t","len":3}],"terms":[["0",[[0,1]]],["1",[[0,2]]],["2024",[[0,3]]],["a",[[0,1]]]]}';
        $header = [
            'format' => 'ai-assistant-knowledge', 'schema_version' => 1, 'package_version' => 'v', 'generated_at' => 'now',
            'partition' => 'shared', 'tenant' => null, 'tokenizer' => 'kb-tok-1', 'chunker' => 'md-1', 'config_fingerprint' => 'fp',
            'input_fingerprint' => 'i', 'counts' => [], 'body_sha256' => hash('sha256', $body), 'hash_algo' => 'sha256',
        ];
        $header['signature'] = PartitionWriter::sign($header, null);

        $partition = $this->reader()->read(json_encode($header)."\n".$body, 'shared', null);

        self::assertSame([[0, 1]], $partition->postings('0'));
        self::assertSame([[0, 2]], $partition->postings('1'));
        self::assertSame([[0, 3]], $partition->postings('2024'));
        self::assertSame(4, $partition->termCount());
    }

    public function test_determinism_independent_of_input_order(): void
    {
        $docs = $this->docs();
        $first = $this->bytes($docs, 'acme', self::KEY);
        $second = $this->bytes(array_reverse($docs), 'acme', self::KEY);
        $third = $this->bytes($this->docs(), 'acme', self::KEY);

        self::assertSame($first, $second);
        self::assertSame($first, $third);

        [$headerA, $bodyA] = explode("\n", $first, 2);
        self::assertSame(json_decode($headerA, true)['body_sha256'], hash('sha256', $bodyA));
    }

    public function test_input_fingerprint_depends_on_paths_hashes_and_tenant_not_order(): void
    {
        $a = [['path' => 'a.md', 'sha256' => '1'], ['path' => 'b.md', 'sha256' => '2']];

        self::assertSame(PartitionWriter::inputFingerprint(null, $a), PartitionWriter::inputFingerprint(null, array_reverse($a)));
        self::assertNotSame(PartitionWriter::inputFingerprint(null, $a), PartitionWriter::inputFingerprint('acme', $a));
        self::assertNotSame(PartitionWriter::inputFingerprint(null, $a), PartitionWriter::inputFingerprint(null, [['path' => 'a.md', 'sha256' => '1']]));
        self::assertNotSame(PartitionWriter::inputFingerprint(null, $a), PartitionWriter::inputFingerprint(null, [['path' => 'a.md', 'sha256' => '1'], ['path' => 'b.md', 'sha256' => '3']]));
    }

    public function test_a_tampered_body_byte_is_refused(): void
    {
        $bytes = $this->bytes($this->docs(), null, self::KEY);
        $tampered = str_replace('Refund policy', 'Refund PoliCy', $bytes);

        self::assertNotSame($bytes, $tampered);
        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($tampered)->state);
    }

    public function test_a_widened_audience_is_refused_even_with_a_recomputed_body_hash(): void
    {
        $bytes = $this->bytes([$this->doc('staff.md', ['secret'], ['ability:view-staff-docs'])], null, self::KEY);
        [$headerLine, $body] = explode("\n", $bytes, 2);
        $header = json_decode($headerLine, true);

        $body = str_replace('ability:view-staff-docs', 'public', $body);
        $header['body_sha256'] = hash('sha256', $body);

        $forged = json_encode($header, JSON_UNESCAPED_SLASHES)."\n".$body;

        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($forged)->state);
    }

    public function test_tampered_header_fields_and_signature_are_refused(): void
    {
        $bytes = $this->bytes($this->docs(), 'acme', self::KEY);
        $name = TenantKey::partitionName('acme');

        foreach (['tenant' => 'globex', 'generated_at' => 'yesterday', 'package_version' => 'v9', 'counts' => ['documents' => 99], 'signature' => str_repeat('0', 64), 'input_fingerprint' => 'x'] as $field => $value) {
            $e = $this->refusal($this->withHeader($bytes, $field, $value), $name, 'acme');
            self::assertSame(PartitionRefused::TAMPERED, $e->state, $field);
        }

        $noSignature = json_decode(explode("\n", $bytes, 2)[0], true);
        unset($noSignature['signature']);
        self::assertSame(PartitionRefused::TAMPERED, $this->refusal(json_encode($noSignature)."\n".explode("\n", $bytes, 2)[1], $name, 'acme')->state);
    }

    public function test_a_body_hash_that_does_not_match_is_refused(): void
    {
        $bytes = $this->bytes($this->docs(), null, self::KEY);

        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($this->withHeader($bytes, 'body_sha256', str_repeat('a', 64)))->state);
    }

    public function test_one_tenants_file_copied_to_another_tenants_name_is_refused(): void
    {
        $acme = $this->bytes($this->docs(), 'acme', self::KEY);

        // Asked for as globex, stored under globex's file name.
        $asGlobex = $this->refusal($acme, TenantKey::partitionName('globex'), 'globex');
        self::assertSame(PartitionRefused::TAMPERED, $asGlobex->state);

        // Even when the reader is told acme but the name is globex's.
        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($acme, TenantKey::partitionName('globex'), 'acme')->state);

        // And a tenant file presented as the shared partition.
        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($acme, 'shared', null)->state);

        // The genuine pairing works.
        $this->reader(self::KEY)->read($acme, TenantKey::partitionName('acme'), 'acme');
        $this->addToAssertionCount(1);
    }

    public function test_stale_partitions(): void
    {
        $bytes = $this->bytes($this->docs(), null, self::KEY);

        self::assertSame(PartitionRefused::STALE, $this->refusal($bytes, 'shared', null, self::KEY, 'other-config')->state);
        self::assertSame(PartitionRefused::STALE, $this->refusal($this->withHeader($bytes, 'schema_version', 2))->state);
        self::assertSame(PartitionRefused::STALE, $this->refusal($this->withHeader($bytes, 'tokenizer', 'kb-tok-2'))->state);
        self::assertSame(PartitionRefused::STALE, $this->refusal($this->withHeader($bytes, 'chunker', 'md-2'))->state);
        self::assertSame(PartitionRefused::STALE, $this->refusal($this->withHeader($bytes, 'format', 'something-else'))->state);
    }

    public function test_key_handling(): void
    {
        $plain = $this->bytes($this->docs(), null, null);
        $signed = $this->bytes($this->docs(), null, self::KEY);

        // Plain hash, no key: accepted by a keyless reader.
        $this->reader(null)->read($plain, 'shared', null);
        // ... but once a key is configured the plain file is refused: stale (re-index), never used.
        self::assertSame(PartitionRefused::STALE, $this->refusal($plain, 'shared', null, self::KEY)->state);
        // A keyed file is refused by a keyless reader and, after key rotation, by one with another key.
        self::assertSame(PartitionRefused::STALE, $this->refusal($signed, 'shared', null, null)->state);
        self::assertSame(PartitionRefused::STALE, $this->refusal($signed, 'shared', null, 'another-key')->state);

        // Same key and a forged signature is still tampered.
        self::assertSame(PartitionRefused::TAMPERED, $this->refusal($this->withHeader($signed, 'signature', str_repeat('0', 64)))->state);
        self::assertSame('sha256', json_decode(explode("\n", $plain, 2)[0], true)['hash_algo']);
    }

    public function test_key_rotation_is_stale_not_tampered_and_the_key_id_leaks_no_key(): void
    {
        $signed = $this->bytes($this->docs(), null, self::KEY);
        $header = json_decode(explode("\n", $signed, 2)[0], true);

        self::assertSame(PartitionWriter::keyId(self::KEY), $header['key_id']);
        self::assertNotSame(PartitionWriter::keyId(self::KEY), PartitionWriter::keyId('another-key'));
        self::assertStringNotContainsString(self::KEY, explode("\n", $signed, 2)[0]);
        self::assertNull(PartitionWriter::keyId(null));
        // A downgrade to the plain algorithm by someone without the key is refused too.
        self::assertSame(PartitionRefused::STALE, $this->refusal($this->withHeader($signed, 'hash_algo', 'sha256'))->state);
    }

    public function test_malformed_files_are_refused(): void
    {
        foreach (['', 'not json', "not json\nbody", "[1,2]\nbody", '{"format":1}'] as $bytes) {
            $e = $this->refusal($bytes);
            self::assertContains($e->state, [PartitionRefused::TAMPERED, PartitionRefused::STALE]);
        }
    }

    public function test_size_limit_is_checked_first(): void
    {
        $bytes = $this->bytes($this->docs(), null, self::KEY);

        try {
            $this->reader(self::KEY, 'fp', 100)->read($bytes, 'shared', null);
            self::fail('Expected the size limit to apply.');
        } catch (PartitionRefused $e) {
            self::assertSame(PartitionRefused::TAMPERED, $e->state);
            self::assertStringContainsString('max_index_bytes', $e->getMessage());
        }
    }
}
