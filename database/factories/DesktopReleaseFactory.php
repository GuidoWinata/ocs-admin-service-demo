<?php

namespace Database\Factories;

use App\Models\DesktopRelease;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DesktopRelease>
 */
class DesktopReleaseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $patch = fake()->unique()->numberBetween(1, 999999);

        return [
            'version' => '1.0.'.$patch,
            'version_major' => 1,
            'version_minor' => 0,
            'version_patch' => $patch,
            'notes' => fake()->sentence(),
            'directory' => 'releases/'.Str::uuid(),
            'signature' => base64_encode('fixture without stored artifact'),
            'sha256' => hash('sha256', 'fixture without stored artifact'),
            'size' => 100,
            'status' => 'draft',
            'uploaded_by' => null,
            'published_by' => null,
            'published_at' => null,
        ];
    }

    public function version(string $version): static
    {
        [$major, $minor, $patch] = array_map('intval', explode('.', $version));

        return $this->state(fn (array $attributes): array => [
            'version' => $version,
            'version_major' => $major,
            'version_minor' => $minor,
            'version_patch' => $patch,
        ]);
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'published',
            'published_at' => now(),
        ]);
    }
}
