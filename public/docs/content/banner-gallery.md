## Website main banner

ROOT can publish an announcement banner near the top of public website pages under **Branding → Website banner & gallery**.

- Enable or disable the banner at any time.
- Upload an image or provide an external image URL.
- Optionally set alt text, a link URL, heading and short body copy.
- Preview the banner before saving; replace or remove it later.

Image URLs must point to a supported image format (PNG, JPG, WebP, GIF or AVIF). Links must be safe http(s) URLs or site paths. The configuration is stored centrally, so no code change is needed to update it.

## Instagram gallery

The homepage can show a prominent Instagram gallery section.

- Enable or disable the section.
- Enter your Instagram profile URL and optional title/subtitle.
- Add individual post, reel or TV links, with optional images, captions and alt text, and order them as you like.
- Only Instagram profile/post links are accepted. OxyFit does not scrape Instagram, store credentials or call private APIs.
- If only a profile link is provided, a graceful fallback card links visitors to your profile.

Images are lazy-loaded, cards are responsive and failed images fall back to a styled placeholder.

## Central storage

In a full app install, settings are stored in the app configuration database and exposed through the public branding payload. For a standalone website deployment, values can be set in `public/data/site-config.json`.
