<?php
require_once __DIR__ . '/../lib/ft/V2/logic/MediaOverlayLogic.php';

function verifyOverlaySetting($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$path = tempnam(__DIR__, 'overlay_');
if ($path === false) throw new RuntimeException('Cannot create settings fixture');
try {
    file_put_contents($path, '{"mediaPreview":true,"mediaProcessing":false,"other":"retained"}');
    verifyOverlaySetting(MediaOverlayLogic::read($path) === array_fill_keys(MediaOverlayLogic::keys(), false), 'Legacy defaults');
    $enabled = array_fill_keys(MediaOverlayLogic::keys(), true);
    MediaOverlayLogic::save($path, $enabled);
    verifyOverlaySetting(MediaOverlayLogic::read($path) === $enabled, 'Enabled round trip');
    $data = json_decode(file_get_contents($path), true);
    verifyOverlaySetting($data['mediaPreview'] === true && $data['mediaProcessing'] === false && $data['other'] === 'retained', 'Other settings preserved');
    MediaOverlayLogic::save($path, array('previewCompass' => false, 'previewEquatorialGrid' => false));
    verifyOverlaySetting(MediaOverlayLogic::read($path)['previewStarNames'] === true &&
        MediaOverlayLogic::read($path)['previewMeteorRadiants'] === true, 'Old clients preserve new preferences');
    foreach (MediaOverlayLogic::keys() as $key) {
        $options = array_fill_keys(MediaOverlayLogic::keys(), false);
        $options[$key] = true;
        verifyOverlaySetting(MediaOverlayLogic::save($path, $options) === $options, 'Independent preference: ' . $key);
    }
    $disabled = array_fill_keys(MediaOverlayLogic::keys(), false);
    MediaOverlayLogic::save($path, $disabled);
    verifyOverlaySetting(MediaOverlayLogic::read($path) === $disabled, 'Disabled round trip');
    $before = file_get_contents($path);
    foreach (array(null, array(), array('previewCompass' => 'true', 'previewEquatorialGrid' => false)) as $bad) {
        try {
            MediaOverlayLogic::save($path, $bad);
            throw new LogicException('Invalid settings accepted');
        } catch (InvalidArgumentException $expected) {}
        verifyOverlaySetting(file_get_contents($path) === $before, 'Invalid settings must not change file');
    }
    file_put_contents($path, '{broken');
    try {
        MediaOverlayLogic::save($path, $enabled);
        throw new LogicException('Corrupt settings overwritten');
    } catch (RuntimeException $expected) {}
    verifyOverlaySetting(file_get_contents($path) === '{broken', 'Corrupt settings preserved');
    echo "PASS: legacy defaults, toggle persistence, other settings preservation, invalid input and corrupt file\n";
} finally {
    unlink($path);
}
