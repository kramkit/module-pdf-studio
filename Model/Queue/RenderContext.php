<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Queue;

/** Record the edition actually selected during one outer export, never an assumed current edition. */
final class RenderContext
{
    private ?array $edition = null;

    public function begin(): void
    {
        $this->edition = [];
    }

    public function profile(int $id, int $revision): void
    {
        if ($this->edition !== null) {
            $this->edition[$id . '/' . $revision] = ['profile_id' => $id, 'profile_revision' => $revision];
        }
    }

    public function finish(): array
    {
        $single = $this->edition && count($this->edition) === 1 ? reset($this->edition) : [];
        $this->edition = null;
        return $single;
    }
}
