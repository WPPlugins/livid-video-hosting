<?php

namespace Livid\Migration;

final class Rewrite_Context {

    /** @var string */
    private $livid_url;

    /** @var string */
    private $livid_player_url;

    /** @var string */
    private $migration_run_id;

    /** @var int */
    private $initiating_user_id;

    public function __construct(
        string $livid_url,
        string $livid_player_url,
        string $migration_run_id,
        int $initiating_user_id
    ) {
        $this->livid_url          = $livid_url;
        $this->livid_player_url   = $livid_player_url;
        $this->migration_run_id   = $migration_run_id;
        $this->initiating_user_id = $initiating_user_id;
    }

    public function get_livid_url(): string {
        return $this->livid_url;
    }

    public function get_livid_player_url(): string {
        return $this->livid_player_url;
    }

    public function get_migration_run_id(): string {
        return $this->migration_run_id;
    }

    public function get_initiating_user_id(): int {
        return $this->initiating_user_id;
    }

    public function to_array(): array {
        return [
            'livid_url'          => $this->livid_url,
            'livid_player_url'   => $this->livid_player_url,
            'migration_run_id'   => $this->migration_run_id,
            'initiating_user_id' => $this->initiating_user_id,
        ];
    }

    public static function from_array( array $data ): self {
        return new self(
            $data['livid_url'],
            $data['livid_player_url'],
            $data['migration_run_id'],
            (int) $data['initiating_user_id']
        );
    }
}
