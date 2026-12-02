<?php

namespace Tests\Feature\Foundation;

use PHPUnit\Framework\Attributes\Test;

class EachTestRequestStartsWithAnEmptyContextTest extends FoundationTestCase
{
    // Edge
    #[Test]
    public function when_one_request_leaves_a_note_in_the_context_then_the_next_request_does_not_see_it(): void
    {
        // Given an earlier request in this test left a note in the context
        $this->leaveANoteInTheContext();

        // When the next request reads the context
        $response = $this->getJson('/api/_test/context-note-read');

        // Then it starts empty, as a request does in a fresh PHP process
        $response->assertOk();
        $response->assertJsonPath('note', null);
    }

    // Happy
    #[Test]
    public function when_a_request_reads_back_its_own_note_then_it_sees_it(): void
    {
        // Given (a request that notes something and reads it back)

        // When
        $response = $this->getJson('/api/_test/context-note-write');

        // Then the context is emptied before a request, never inside one
        $response->assertOk();
        $response->assertJsonPath('note', 'left by an earlier request');
    }

    protected function leaveANoteInTheContext(): void
    {
        $this->getJson('/api/_test/context-note-write');
    }
}
