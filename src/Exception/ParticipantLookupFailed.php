<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Exception;

use Loppep\PeppolDirectoryClient\Data\IdType;
use RuntimeException;
use Throwable;

/**
 * The SML or the SMP could not be asked whether a participant is registered, so the answer is unknown.
 */
class ParticipantLookupFailed extends RuntimeException
{
    /**
     * @var IdType
     */
    private IdType $participantId;

    /**
     * @param IdType $participantId
     * @param string $message
     * @param Throwable|null $previous
     */
    public function __construct(IdType $participantId, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);

        $this->participantId = $participantId;
    }

    /**
     * @param IdType $participantId
     * @param string $reason
     * @param Throwable|null $previous
     * @return ParticipantLookupFailed
     */
    public static function because(IdType $participantId, string $reason, ?Throwable $previous = null): ParticipantLookupFailed
    {
        return new ParticipantLookupFailed(
            $participantId,
            "Could not verify Peppol participant {$participantId->scheme}::{$participantId->value}: {$reason}",
            $previous
        );
    }

    /**
     * @return IdType
     */
    public function getParticipantId(): IdType
    {
        return $this->participantId;
    }
}
