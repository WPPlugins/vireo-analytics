<?php

declare(strict_types=1);

namespace VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO;

use VireoAnalytics\Vendor\WP\McpSchema\Common\Protocol\DTO\Result;
use VireoAnalytics\Vendor\WP\McpSchema\Common\Traits\ValidatesRequiredFields;
use VireoAnalytics\Vendor\WP\McpSchema\Server\Lifecycle\Union\ServerResultInterface;

/**
 * The server's response to a completion/complete request
 *
 * @since 2024-11-05
 *
 * @mcp-domain Server
 * @mcp-subdomain Core
 * @mcp-version 2025-11-25
 */
class CompleteResult extends Result implements ServerResultInterface
{
    use ValidatesRequiredFields;

    /**
     * Wire keys this class models. Anything else is kept in $additionalProperties.
     *
     * @var array<int, string>
     */
    private const KNOWN_KEYS = ['_meta', 'completion'];

    /**
     * @since 2024-11-05
     *
     * @var \VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO\CompleteResultCompletion
     */
    protected CompleteResultCompletion $completion;

    /**
     * @param \VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO\CompleteResultCompletion $completion @since 2024-11-05
     * @param array<string, mixed>|null $_meta @since 2024-11-05
     * @param array<string, mixed>|null $additionalProperties
     */
    public function __construct(
        CompleteResultCompletion $completion,
        ?array $_meta = null,
        ?array $additionalProperties = null
    ) {
        parent::__construct($_meta, $additionalProperties);
        $this->completion = $completion;
    }

    /**
     * Creates an instance from an array.
     *
     * @param array{
     *     _meta?: array<string, mixed>|null,
     *     completion: array<string, mixed>|\VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO\CompleteResultCompletion
     * } $data
     * @phpstan-param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        self::assertRequired($data, ['completion']);

        /** @var \VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO\CompleteResultCompletion $completion */
        $completion = is_array($data['completion'])
            ? CompleteResultCompletion::fromArray(self::asArray($data['completion']))
            : $data['completion'];

        return new self(
            $completion,
            self::asArrayOrNull($data['_meta'] ?? null),
            self::additionalFields($data, self::KNOWN_KEYS)
        );
    }

    /**
     * Converts the instance to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = parent::toArray();

        $result['completion'] = $this->completion->toArray();

        return $result;
    }

    /**
     * @return \VireoAnalytics\Vendor\WP\McpSchema\Server\Core\DTO\CompleteResultCompletion
     */
    public function getCompletion(): CompleteResultCompletion
    {
        return $this->completion;
    }
}
