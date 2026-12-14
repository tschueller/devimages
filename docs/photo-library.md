# Photo library

Your own photos belong in `library/own/`, each as an image file with a `.json` file of the same name. Updates leave this folder unchanged; it is neither in git nor in the release package, **so back it up yourself**. Do not change the shipped photos in `library/images/`.

**All photos are publicly accessible** and listed on `/credits/` and at `/api/photos`, whatever their license.

## Adding a photo

```
php bin/devimg library:add holiday.jpg
```

The command asks for title, short description, categories, author and license (Enter accepts the suggestion). It turns the photo upright, scales it down to at most 2400 px, stores it as JPEG and **removes all metadata including the GPS position**. Your original stays unchanged, and existing entries are never overwritten.

`php bin/devimg library:add --help` shows the options for passing everything without questions. JPEG, PNG and WebP are read; export HEIC as JPEG first.

**Without a shell on the hosting:** run the command in a local copy and upload the two new files from `library/own/` by FTP. The new photo is available immediately.

## Metadata

You can also create the files yourself, for example `library/own/harbour-dawn.jpg` and `harbour-dawn.json`. The file name is the ID in the URL: lower-case letters, digits and `-`, at most 64 characters.

```json
{
    "title": "Harbour at dawn",
    "categories": ["city"],
    "author": "Jane Doe",
    "license": "All rights reserved",
    "alt": "Fishing boats in a calm harbour at sunrise."
}
```

| Field | Required | Meaning |
|---|---|---|
| `title`, `alt` | yes | display name and short description of the motif (preferably in English) |
| `categories` | yes | at least one name of `a-z`, `0-9`, `-` |
| `author`, `license` | yes | author and license |
| `license_url` | yes, except for `All rights reserved` | link to the license text |
| `source_url` | for photos by others | page the photo comes from |
| `retrieved` | no | date of retrieval |

`php bin/devimg library:check` (or the diagnostics) names every photo that is not served, with the reason.

## Categories

A category exists as soon as a photo names it. Your own titles and descriptions are optional and go into `library/own/categories.json`:

```json
{ "city": { "title": "Cities", "description": "Streets, harbours and skylines." } }
```

An entry can also replace the texts of a shipped category. `categories` is reserved and cannot be a photo ID.

## Replacing and removing

- **Replace:** overwrite the file under the same name. The change is detected if the size or the modification time differs. Browsers keep showing the old image for up to 7 days.
- **Remove:** delete the image and its `.json` file.

If you always need the same image, use `id`. A `seed` can return a different photo after the library has changed.

## Licenses

- **Your own pictures:** “All rights reserved” allows no reuse, but does not prevent anyone from retrieving the photo. `CC0-1.0` releases the photo for everyone and cannot be undone.
- **Photos by others:** only with a license that allows delivering cropped copies, with license and source stated. Being available free of charge is not enough.
- **Shipped with the project:** only CC0 or public domain with proven origin. Not suitable are CC-BY/-SA (attribution cannot be ensured with delivery by URL), Unsplash, Pexels, Pixabay, and images with recognisable people, brands or unclear rights. `library:check` flags licenses that need a review.

Origin and license of every shipped photo are recorded in its `.json` file and in [library/CREDITS.md](../library/CREDITS.md), general notes in [THIRD_PARTY_NOTICES.md](../THIRD_PARTY_NOTICES.md).
