# AI Image & Video Disclosure Labels 3.1.0

## Content Credentials and IPTC detection

Many AI tools and some cameras embed provenance data in the image file: C2PA Content Credentials (for example ChatGPT, Adobe Firefly, Google Gemini) or the IPTC digital source type. Version 3.1.0 reads this data when an image is uploaded and turns it into an AI status suggestion in the Media Library.

- Runs locally; nothing is sent to an external service.
- Reads the original upload before other plugins can strip metadata (`wp_handle_upload`, priority 1).
- Formats: JPEG (APP11 JUMBF), PNG (`caBX`), WebP (`C2PA` chunk); IPTC digital source type from XMP in any format.
- Suggestions: created by generative AI → AI-generated; composite with generative AI → AI-modified; declared camera capture → No AI used.
- Setting: suggest (default), apply AI-generated/AI-modified automatically to new uploads, or off. “No AI used” is never applied automatically.
- Bulk actions for existing images: “Read Content Credentials”, “Apply Content Credentials suggestion”.

Signatures are not verified. Embedded data is a claim made by the creating tool, and many platforms strip it, so a file without provenance data can still be AI-generated.

## Also in this release

- Performance: the frontend script no longer forces a synchronous layout while the page loads.
- Tested with WordPress 7.2.
