<?php

namespace ControleOnline\Registry;

/** Marks a value to be bound as bytea. */
final class PgBinary
{
    public function __construct(public readonly string $bytes)
    {
    }
}
