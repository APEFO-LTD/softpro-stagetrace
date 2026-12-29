<?php
/**
 * What WordPress knows about the target of a redirect.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

enum Target {
	case Found;
	case Unpublished;
	/** Not a mistake yet: a plugin or a file may answer for it. The request decides. */
	case Unknown;
}
