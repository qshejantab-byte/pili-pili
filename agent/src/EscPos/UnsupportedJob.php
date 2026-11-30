<?php

namespace PiliAgent\EscPos;

/** The job cannot be printed by this agent version. Retrying will not help. */
final class UnsupportedJob extends \RuntimeException {}
