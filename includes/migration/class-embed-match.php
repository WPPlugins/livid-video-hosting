<?php

namespace Livid\Migration;

final class Embed_Match {

    /** @var string */
    private $embed_id;

    /** @var int */
    private $post_id;

    /** @var string */
    private $type;

    /** @var string */
    private $vimeo_id;

    /** @var array */
    private $locator;

    /** @var array */
    private $display;

    public function __construct(
        string $embed_id,
        int $post_id,
        string $type,
        string $vimeo_id,
        array $locator,
        array $display
    ) {
        $this->embed_id = $embed_id;
        $this->post_id  = $post_id;
        $this->type     = $type;
        $this->vimeo_id = $vimeo_id;
        $this->locator  = $locator;
        $this->display  = $display;
    }

    public function get_embed_id(): string {
        return $this->embed_id;
    }

    public function get_post_id(): int {
        return $this->post_id;
    }

    public function get_type(): string {
        return $this->type;
    }

    public function get_vimeo_id(): string {
        return $this->vimeo_id;
    }

    public function get_locator(): array {
        return $this->locator;
    }

    public function get_display(): array {
        return $this->display;
    }

    public function to_array(): array {
        return [
            'embed_id' => $this->embed_id,
            'post_id'  => $this->post_id,
            'type'     => $this->type,
            'vimeo_id' => $this->vimeo_id,
            'locator'  => $this->locator,
            'display'  => $this->display,
        ];
    }

    public static function from_array( array $data ): self {
        return new self(
            $data['embed_id'],
            (int) $data['post_id'],
            $data['type'],
            $data['vimeo_id'],
            $data['locator'],
            $data['display']
        );
    }
}
