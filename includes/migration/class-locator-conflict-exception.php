<?php

namespace Livid\Migration;

/**
 * Thrown by a strategy when the embed a locator points at cannot be verified:
 * the content at the scanned position has changed, the embed is gone, or the
 * same video now appears more than once so the selected one cannot be told
 * apart. The migrator records these as conflicts for a human to look at.
 * Nothing is rewritten.
 */
class Locator_Conflict_Exception extends Rewrite_Exception {}
