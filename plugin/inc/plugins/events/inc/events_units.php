<?php
/**
 * MyBB Event Plugin - Regions run by another unit
 *
 * A garrison serves its own territory, but members living near a border troop at the
 * neighbouring garrison's events too, and those are cross-posted here so members can sign
 * up as usual. A region can therefore name the unit that runs it - another garrison - and
 * carry that unit's logo. Every event filed under such a region says that this is not the
 * real signup sheet and links to the one that is (the event's `external_signup_url`).
 *
 * Nothing else about the event changes: it is signed up to, reminded about, reported on
 * and counted exactly like one of the garrison's own.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

// A unit's name is shown in a sentence, not filed anywhere, so this is only a sanity cap.
define('EVENTS_UNIT_NAME_MAX_LENGTH', 100);
define('EVENTS_UNIT_LOGO_MAX_BYTES', 1048576);
// The event column is varchar(255).
define('EVENTS_SIGNUP_URL_MAX_LENGTH', 255);

/**
 * The regions run by another unit, as the settings page saved them.
 *
 * Stored as JSON in one setting rather than as Region=value pairs like the forum map,
 * because a unit's name is free text and may well contain a comma. Keyed by region name,
 * so it is re-keyed whenever a region is renamed or deleted - see events_admin_regions.php.
 * A region missing from the map, or with no unit, is the garrison's own.
 *
 * @return array region => array('unit' => string, 'logo' => string path from the board root)
 */
function events_region_units()
{
    $stored = json_decode((string)events_get_setting('region_units'), true);
    if(!is_array($stored))
    {
        return array();
    }

    $units = array();
    foreach($stored as $region => $entry)
    {
        if(!is_array($entry))
        {
            continue;
        }

        $unit = isset($entry['unit']) && is_string($entry['unit']) ? trim($entry['unit']) : '';
        $logo = isset($entry['logo']) && is_string($entry['logo']) ? trim($entry['logo']) : '';

        if((string)$region !== '' && ($unit !== '' || $logo !== ''))
        {
            $units[(string)$region] = array('unit' => $unit, 'logo' => $logo);
        }
    }

    return $units;
}

/**
 * Turn a region => unit map back into the setting's stored form.
 *
 * @param array $units region => array('unit' => string, 'logo' => string)
 * @return string
 */
function events_build_region_units_setting(array $units)
{
    $stored = array();

    foreach($units as $region => $entry)
    {
        $unit = isset($entry['unit']) ? trim((string)$entry['unit']) : '';
        $logo = isset($entry['logo']) ? trim((string)$entry['logo']) : '';

        if((string)$region !== '' && ($unit !== '' || $logo !== ''))
        {
            $stored[(string)$region] = array('unit' => $unit, 'logo' => $logo);
        }
    }

    return $stored ? json_encode($stored) : '';
}

/**
 * The unit running a region, or null when the garrison runs it itself.
 *
 * @param string $region
 * @return array|null array('unit' => string, 'logo' => string)
 */
function events_region_unit($region)
{
    $units = events_region_units();
    $region = (string)$region;

    if($region === '' || !isset($units[$region]) || $units[$region]['unit'] === '')
    {
        return null;
    }

    return $units[$region];
}

/**
 * The regions on the list that another unit runs. The event forms only ask for a signup
 * sheet when there are some, and only while one of them is chosen.
 *
 * @return array of string
 */
function events_unit_regions()
{
    $regions = array();

    foreach(events_regions() as $region)
    {
        if(events_region_unit($region) !== null)
        {
            $regions[] = $region;
        }
    }

    return $regions;
}

/**
 * What an event run by another unit needs to say so.
 *
 * An event another board publishes here through Garrison Connect is run by that board's
 * garrison, whatever region it is shown in. Out of territory its real signup sheet is the
 * event on their board, the same as for a region another unit runs; with full signups,
 * signing up here signs a member up there, and there is no other sheet to point at.
 *
 * @param array $event Event row
 * @return array|null array('unit' => string, 'logo_url' => string, 'signup_url' => string,
 *         'mode' => 'oot' or 'full'), either URL '' when there is none; null for the
 *         garrison's own events
 */
function events_event_unit(array $event)
{
    if(!empty($event['connect_mirror_id']))
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
        return events_connect_mirror_unit($event);
    }

    $unit = events_region_unit(isset($event['region']) ? $event['region'] : '');
    if($unit === null)
    {
        return null;
    }

    return array(
        'unit'       => $unit['unit'],
        'logo_url'   => events_unit_logo_url($unit['logo']),
        // Read defensively: a board that has not run the upgrade adding it has no column.
        'signup_url' => isset($event['external_signup_url']) ? trim((string)$event['external_signup_url']) : '',
        'mode'       => 'oot',
    );
}

/**
 * The address a stored logo is served from.
 *
 * @param string $path From the board root, as events_store_unit_logo() returns it
 * @return string '' for none
 */
function events_unit_logo_url($path)
{
    global $mybb;

    $path = trim((string)$path);
    if($path === '')
    {
        return '';
    }

    return rtrim($mybb->settings['bburl'], '/') . '/' . ltrim($path, '/');
}

/**
 * Whether a signup sheet address is one the plugin will link to: a web address, and one
 * that can sit inside an href and a BBCode [url=] without escaping out of either.
 *
 * @param string $url
 * @return bool
 */
function events_valid_signup_url($url)
{
    $url = (string)$url;

    return my_strlen($url) <= EVENTS_SIGNUP_URL_MAX_LENGTH
        && preg_match('#^https?://[^\s/?\#]+#i', $url)
        && !preg_match('#[\s"\'<>\[\]\\\\]#', $url)
        && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/**
 * The warning that this is not the real signup sheet, for the event card and the last
 * step of signing up.
 *
 * @param array $event Event row
 * @param string $id Element id
 * @return string HTML, '' for the garrison's own events
 */
function events_unit_notice_html(array $event, $id)
{
    $unit = events_event_unit($event);
    if($unit === null)
    {
        return '';
    }

    $html = '<p class="events_notice events_unit_notice" id="' . htmlspecialchars_uni($id) . '">'
        . 'This event is run by <strong class="events_unit_name">' . htmlspecialchars_uni($unit['unit']) . '</strong>.';

    // Signing up here is signing up with them.
    if($unit['mode'] === 'full')
    {
        return $html . '</p>';
    }

    $html .= ' Signing up here doesn\'t sign you up with them';

    if($unit['signup_url'] !== '')
    {
        // A new tab: on the signup form, following it in place would throw away the
        // answers given so far.
        $html .= ': <a href="' . htmlspecialchars_uni($unit['signup_url']) . '" class="events_unit_signup_link"'
            . ' target="_blank" rel="noopener noreferrer">sign up on their signup sheet</a> too.';
    }
    else
    {
        $html .= '.';
    }

    return $html . '</p>';
}

/**
 * The unit's logo for the event card, or nothing.
 *
 * @param array $event Event row
 * @return string HTML
 */
function events_unit_logo_html(array $event)
{
    $unit = events_event_unit($event);
    if($unit === null || $unit['logo_url'] === '')
    {
        return '';
    }

    return '<img src="' . htmlspecialchars_uni($unit['logo_url']) . '" class="event_unit_logo" id="event_unit_logo"'
        . ' alt="' . htmlspecialchars_uni($unit['unit']) . '" title="' . htmlspecialchars_uni($unit['unit']) . '" />';
}

/**
 * Where uploaded logos live, relative to the board root: an events folder in the board's
 * uploads directory. A board whose uploads path is absolute has nothing to serve it from
 * that this can work out, so it falls back to MyBB's default.
 *
 * @return string no leading or trailing slash
 */
function events_unit_logo_dir()
{
    global $mybb;

    $uploads = isset($mybb->settings['uploadspath']) ? trim((string)$mybb->settings['uploadspath']) : '';
    $uploads = preg_replace('#^\./+#', '', $uploads);

    if($uploads === '' || $uploads[0] === '/' || strpos($uploads, '..') !== false || preg_match('#^[a-z]+:#i', $uploads))
    {
        $uploads = 'uploads';
    }

    return trim($uploads, '/') . '/events';
}

/**
 * Whether a path names a logo this plugin stored, and so is one it may delete. Anything
 * else - a hand-edited setting pointing at the theme's images, say - is left alone.
 *
 * @param string $path
 * @return bool
 */
function events_is_unit_logo_path($path)
{
    return (bool)preg_match('#^(?:[A-Za-z0-9_-]+/)+events/unit_[0-9a-f]{16,}\.(?:png|jpe?g|gif|webp|svg)$#', (string)$path)
        && strpos((string)$path, '..') === false;
}

/**
 * Delete a stored logo. Quietly does nothing for a path it did not store or that is
 * already gone.
 *
 * @param string $path
 */
function events_delete_unit_logo($path)
{
    if(events_is_unit_logo_path($path) && is_file(MYBB_ROOT . $path))
    {
        @unlink(MYBB_ROOT . $path);
    }
}

/**
 * Delete every logo this plugin stored, for uninstall.
 */
function events_delete_all_unit_logos()
{
    $dir = MYBB_ROOT . events_unit_logo_dir();

    foreach((array)glob($dir . '/unit_*') as $file)
    {
        if(is_string($file) && events_is_unit_logo_path(events_unit_logo_dir() . '/' . basename($file)))
        {
            @unlink($file);
        }
    }
}

/**
 * Why an SVG cannot be used as a logo, or '' when it can.
 *
 * An uploaded SVG is served from the board's own domain, and opened directly rather than
 * through an <img> it runs any script it carries with the board's cookies. Only admins
 * upload these, but a logo is the kind of file that gets downloaded from somebody else's
 * site, so anything able to run script or reach out is refused rather than cleaned up.
 *
 * @param string $contents
 * @return string
 */
function events_unit_svg_error($contents)
{
    if(!preg_match('#<svg[\s>]#i', $contents))
    {
        return "is not an SVG image";
    }

    if(preg_match('#<\s*(?:script|foreignObject|iframe|embed|object)\b#i', $contents)
        || preg_match('#<!ENTITY#i', $contents)
        || preg_match('#\son[a-z]+\s*=#i', $contents)
        || preg_match('#javascript\s*:#i', $contents))
    {
        return "contains a script, which an uploaded logo cannot";
    }

    // Links within the file and embedded images are fine; anything else would have the
    // logo fetch from, or send a viewer to, another site.
    if(preg_match_all('#(?:xlink:)?href\s*=\s*["\']\s*([^"\']*)#i', $contents, $matches))
    {
        foreach($matches[1] as $href)
        {
            if($href !== '' && $href[0] !== '#' && stripos($href, 'data:image/') !== 0)
            {
                return "links to another file, which an uploaded logo cannot";
            }
        }
    }

    return '';
}

/**
 * Another board's SVG logo with everything that could run script or reach out taken out,
 * or '' when there is nothing safe left to keep.
 *
 * An upload is refused over the same things (events_unit_svg_error()), so the admin
 * uploading it hears why. A logo fetched from another board has nobody here to tell, and
 * refusing it would leave that garrison with no logo over an exporter's leftovers, so it
 * is rebuilt from an allowlist instead and stays a vector: elements that draw, attributes
 * that are not event handlers, and references only to fragments of the same file or to
 * embedded raster images. What comes out still has to pass events_unit_svg_error().
 *
 * @param string $contents
 * @return string
 */
function events_unit_svg_sanitise($contents)
{
    $contents = (string)$contents;

    // A DOCTYPE is the only way to declare an entity, and nothing a logo needs.
    if(!class_exists('DOMDocument') || preg_match('#<!DOCTYPE|<!ENTITY#i', $contents))
    {
        return '';
    }

    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->loadXML($contents, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $root = $loaded ? $doc->documentElement : null;
    if(!$root || $root->namespaceURI !== 'http://www.w3.org/2000/svg' || $root->localName !== 'svg')
    {
        return '';
    }

    events_unit_svg_clean_element($root);

    // The root alone: a stylesheet processing instruction sits outside it.
    $clean = $doc->saveXML($root);

    return is_string($clean) && $clean !== '' && events_unit_svg_error($clean) === '' ? $clean : '';
}

/**
 * Strip one element of an SVG down to what events_unit_svg_sanitise() keeps, and its
 * children with it.
 *
 * @param DOMElement $element
 */
function events_unit_svg_clean_element(DOMElement $element)
{
    $svg = 'http://www.w3.org/2000/svg';
    $xlink = 'http://www.w3.org/1999/xlink';
    $xml = 'http://www.w3.org/XML/1998/namespace';

    $attributes = array();
    for($i = 0; $i < $element->attributes->length; $i++)
    {
        $attributes[] = $element->attributes->item($i);
    }

    foreach($attributes as $attribute)
    {
        $namespace = $attribute->namespaceURI;
        $name = strtolower($attribute->localName);
        $value = trim($attribute->value);

        if($namespace === $xlink || ($namespace === null && $name === 'href'))
        {
            $keep = $name === 'href' && (($value !== '' && $value[0] === '#')
                || ($element->localName === 'image' && preg_match('#^data:image/(?:png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]*$#i', $value)));
        }
        elseif($namespace === $xml)
        {
            $keep = $name === 'space' || $name === 'lang';
        }
        elseif($namespace !== null || strpos($name, 'on') === 0)
        {
            $keep = false;
        }
        else
        {
            $clean = events_unit_svg_css($attribute->value);
            if($clean !== $attribute->value && $clean !== '')
            {
                $element->setAttribute($attribute->name, $clean);
            }
            $keep = $clean !== '';
        }

        if(!$keep)
        {
            $element->removeAttributeNode($attribute);
        }
    }

    if($element->localName === 'style')
    {
        $css = events_unit_svg_css($element->textContent);
        while($element->firstChild)
        {
            $element->removeChild($element->firstChild);
        }
        $element->appendChild($element->ownerDocument->createTextNode($css));
        return;
    }

    $children = array();
    foreach($element->childNodes as $child)
    {
        $children[] = $child;
    }

    // Indexed, since unwrapping a link adds what it held to the list.
    for($i = 0; $i < count($children); $i++)
    {
        $child = $children[$i];

        if($child instanceof DOMText)
        {
            // CDATA too: outside a stylesheet it is only text.
            continue;
        }

        if(!$child instanceof DOMElement || $child->namespaceURI !== $svg)
        {
            $element->removeChild($child);
            continue;
        }

        // A link would send a viewer elsewhere; what it wraps is still part of the drawing.
        if($child->localName === 'a')
        {
            while($child->firstChild)
            {
                $grandchild = $child->firstChild;
                $element->insertBefore($grandchild, $child);
                if($grandchild instanceof DOMElement)
                {
                    $children[] = $grandchild;
                }
                elseif(!$grandchild instanceof DOMText)
                {
                    $element->removeChild($grandchild);
                }
            }
            $element->removeChild($child);
            continue;
        }

        if(!in_array($child->localName, events_unit_svg_elements(), true))
        {
            $element->removeChild($child);
            continue;
        }

        events_unit_svg_clean_element($child);
    }
}

/**
 * The SVG elements a sanitised logo keeps: shapes, text, paint servers, clipping and
 * filters. Not script, foreignObject, animation (which can rewrite an href) or feImage
 * (which fetches one).
 *
 * @return array
 */
function events_unit_svg_elements()
{
    return array(
        'svg', 'g', 'defs', 'symbol', 'use', 'switch', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'image',
        'text', 'tspan', 'textPath',
        'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker',
        'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite',
        'feConvolveMatrix', 'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight',
        'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR',
        'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset',
        'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence',
    );
}

/**
 * A stylesheet or attribute value from an SVG with anything that fetches taken out:
 * imports dropped and every url() that is not a fragment of the same file made "none".
 * '' when it cannot be read safely at all.
 *
 * @param string $css
 * @return string
 */
function events_unit_svg_css($css)
{
    $css = (string)$css;

    // An escape can spell any of what follows in a way none of it would match.
    if(strpos($css, '\\') !== false || strpos($css, '<') !== false
        || preg_match('#expression\s*\(|javascript\s*:|-moz-binding|behavior\s*:|image-set\s*\(|image\s*\(|cross-fade\s*\(#i', $css))
    {
        return '';
    }

    $css = preg_replace('#@import\b[^;]*;?#i', '', $css);
    $css = preg_replace_callback('#url\s*\(\s*([\'"]?)\s*(.*?)\s*\1\s*\)#is', function($match)
    {
        return $match[2] !== '' && $match[2][0] === '#' ? $match[0] : 'none';
    }, $css);

    // Anything still reading url( was not closed in a way the pattern above could see.
    return preg_match('#url\s*\(\s*[\'"]?\s*[^\s\'"\#]#i', $css) ? '' : (string)$css;
}

/**
 * The extension a logo is stored under, from the name it came with.
 *
 * @param string $name A file name or a URL's path
 * @return string Lower case, jpeg as jpg
 */
function events_unit_logo_extension($name)
{
    $extension = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));

    return $extension === 'jpeg' ? 'jpg' : $extension;
}

/**
 * Why a file cannot be used as a logo, or '' when it can: what it really is, read from
 * its contents rather than from its name.
 *
 * @param string $contents
 * @param string $extension From events_unit_logo_extension()
 * @return string Finishes "Hunter's logo ..."
 */
function events_unit_logo_problem($contents, $extension)
{
    $types = array(
        'png'  => IMAGETYPE_PNG,
        'jpg'  => IMAGETYPE_JPEG,
        'gif'  => IMAGETYPE_GIF,
        'webp' => defined('IMAGETYPE_WEBP') ? IMAGETYPE_WEBP : -1,
    );

    if($extension === 'svg')
    {
        return events_unit_svg_error((string)$contents);
    }

    if(!isset($types[$extension]))
    {
        return "must be a PNG, JPEG, GIF, WebP or SVG image";
    }

    $image = (string)$contents !== '' ? @getimagesizefromstring((string)$contents) : false;
    if(!$image || (int)$image[2] !== $types[$extension])
    {
        return "is not a " . strtoupper($extension) . " image";
    }

    return '';
}

/**
 * A new path to keep a logo at, with the folder made if it is not there yet.
 *
 * Each logo gets a name of its own rather than one per region or board, so a browser
 * holding the old logo in its cache never shows it in place of the new one.
 *
 * @param string $extension
 * @return string From the board root, or '' when the folder cannot be made
 */
function events_unit_logo_new_path($extension)
{
    $dir = events_unit_logo_dir();
    $target_dir = MYBB_ROOT . $dir;

    if(!is_dir($target_dir))
    {
        @mkdir($target_dir, 0755, true);
        // MyBB's own upload folders carry an empty index so the folder cannot be listed.
        @file_put_contents($target_dir . '/index.html', "<html>\n<head>\n<title></title>\n</head>\n<body>\n&nbsp;\n</body>\n</html>");
    }

    return is_dir($target_dir) ? $dir . '/unit_' . bin2hex(random_bytes(8)) . '.' . $extension : '';
}

/**
 * Check and keep an uploaded logo.
 *
 * @param array $file One entry of $_FILES
 * @param string $label What to call it in an error ("Hunter's logo")
 * @param array $errors Appended to
 * @return string the stored path from the board root, or '' when nothing was stored
 */
function events_store_unit_logo(array $file, $label, array &$errors)
{
    $error = isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
    if($error === UPLOAD_ERR_NO_FILE)
    {
        return '';
    }

    $name = isset($file['name']) ? (string)$file['name'] : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    $size = isset($file['size']) ? (int)$file['size'] : 0;

    if($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || $size > EVENTS_UNIT_LOGO_MAX_BYTES)
    {
        $errors[] = $label . " is too big - 1 MB at most.";
        return '';
    }

    if($error !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp))
    {
        $errors[] = $label . " could not be uploaded. Please try again.";
        return '';
    }

    $extension = events_unit_logo_extension($name);
    $problem = events_unit_logo_problem((string)file_get_contents($tmp), $extension);
    if($problem !== '')
    {
        $errors[] = $label . " " . $problem . ".";
        return '';
    }

    $path = events_unit_logo_new_path($extension);

    if($path === '' || !@move_uploaded_file($tmp, MYBB_ROOT . $path))
    {
        $errors[] = $label . " could not be saved: the folder " . htmlspecialchars_uni(events_unit_logo_dir()) . " is not writable.";
        return '';
    }

    @chmod(MYBB_ROOT . $path, 0644);

    return $path;
}

/**
 * Keep a logo that came from somewhere other than an upload - another board's, fetched
 * through Garrison Connect - after the same checks an upload gets. An SVG is sanitised
 * first (events_unit_svg_sanitise()) rather than refused.
 *
 * @param string $contents
 * @param string $extension From events_unit_logo_extension()
 * @return string the stored path from the board root, or '' when it was refused or could
 *                not be written
 */
function events_store_unit_logo_contents($contents, $extension)
{
    $contents = (string)$contents;

    if($extension === 'svg' && $contents !== '' && strlen($contents) <= EVENTS_UNIT_LOGO_MAX_BYTES)
    {
        $contents = events_unit_svg_sanitise($contents);
    }

    if($contents === '' || strlen($contents) > EVENTS_UNIT_LOGO_MAX_BYTES || events_unit_logo_problem($contents, $extension) !== '')
    {
        return '';
    }

    $path = events_unit_logo_new_path($extension);
    if($path === '' || @file_put_contents(MYBB_ROOT . $path, $contents) !== strlen($contents))
    {
        if($path !== '')
        {
            events_delete_unit_logo($path);
        }
        return '';
    }

    @chmod(MYBB_ROOT . $path, 0644);

    return $path;
}
