# AI Image & Video Disclosure Labels 3.0.3

3.0.3 is a small PHP 8.5 compatibility maintenance release.

## Fixed

- The automatic badge-color calculation (average image color) no longer calls `imagedestroy()` on PHP 8.0 and newer. The function has had no effect since PHP 8.0 and is deprecated as of PHP 8.5, where each call wrote a deprecation notice to the error log.
- PHP 7.4 still releases the temporary GD images explicitly.

No behavior, setting, stored data, AI-analysis or frontend output was changed by this release.
