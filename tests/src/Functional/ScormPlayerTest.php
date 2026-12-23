<?php

declare(strict_types=1);

namespace Drupal\Tests\scorm_player\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\node\NodeInterface;
use Drupal\scorm_player\PackageManager;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\file\Functional\FileFieldCreationTrait;
use Drupal\Tests\scorm_player\Traits\ScormPackageTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests uploading and playing packages.
 */
#[Group('scorm_player')]
#[RunTestsInSeparateProcesses]
class ScormPlayerTest extends BrowserTestBase {

  use FileFieldCreationTrait;
  use ScormPackageTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['field_ui', 'file', 'node', 'scorm_player'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'course']);
    $this->createFileField('field_scorm', 'node', 'course', [], ['file_extensions' => 'scorm zip']);
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'administer node display',
      'administer node fields',
    ]));
    // The settings are only offered through the user interface here.
    $this->drupalGet('admin/structure/types/manage/course/fields/node.course.field_scorm');
    $this->submitForm(['third_party_settings[scorm_player][enabled]' => TRUE], 'Save settings');
    $this->assertTrue(FieldConfig::loadByName('node', 'course', 'field_scorm')->getThirdPartySetting('scorm_player', 'enabled'));
    $this->drupalGet('admin/structure/types/manage/course/display/default');
    $this->submitForm(['fields[field_scorm][type]' => 'scorm_player', 'fields[field_scorm][region]' => 'content'], 'Save');
  }

  /**
   * Uploads a package to a new course and returns the course, if it was saved.
   */
  private function upload(string $name, array $files, bool $published = TRUE): ?NodeInterface {
    $path = $this->container->get('file_system')->realpath('temporary://') . '/' . $name;
    $this->createZip($path, $files);
    $this->drupalGet('node/add/course');
    $title = $this->randomMachineName();
    $this->submitForm([
      'title[0][value]' => $title,
      'files[field_scorm_0]' => $path,
      'status[value]' => $published,
    ], 'Save');
    return $this->drupalGetNodeByTitle($title, TRUE) ?: NULL;
  }

  /**
   * Tests the whole way from the upload to the delivered files.
   */
  public function testPlayer(): void {
    $files = [
      'imsmanifest.xml' => $this->manifest('sub%20dir/index.html?a=1'),
      'sub dir/index.html' => '<script src="../app.js"></script>',
      'app.js' => 'let x;',
    ];

    // Without the permission nothing is unpacked.
    $permissions = [
      'access content',
      'administer nodes',
      'create course content',
      'edit any course content',
    ];
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->assertNull($this->upload('course.scorm', $files));
    $this->assertSession()->pageTextContains('You are not allowed to upload SCORM packages.');

    $editor = $this->drupalCreateUser(['upload scorm packages', ...$permissions]);
    $this->drupalLogin($editor);
    $this->assertNull($this->upload('bad.zip', ['index.html' => 'x']));
    $this->assertSession()->pageTextContains('imsmanifest.xml is missing');

    $node = $this->upload('course.scorm', $files);
    $file = $node->get('field_scorm')->entity;
    $this->assertStringEndsWith('/scorm-player/' . $file->id() . '/play', $this->assertSession()->elementExists('css', 'iframe')->getAttribute('src'));

    $this->drupalGet('scorm-player/' . $file->id() . '/play');
    $this->assertSession()->elementAttributeContains('css', 'html', 'data-scorm-version', '1.2');
    $src = $this->assertSession()->elementExists('css', 'iframe')->getAttribute('src');
    $this->assertStringEndsWith('/system/files/scorm-player/' . $file->id() . '/sub%20dir/index.html?a=1', $src);

    $base = 'system/files/scorm-player/' . $file->id() . '/';
    $this->drupalGet($base . 'app.js');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'text/javascript');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'private');
    $this->assertSession()->responseHeaderEquals('X-Content-Type-Options', 'nosniff');
    $this->drupalGet($base . 'missing.js');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('scorm-player/' . $file->id() . '/content', ['query' => ['scorm_player_path' => '../../../settings.php']]);
    $this->assertSession()->statusCodeEquals(404);

    // Visitors see published courses only.
    $this->drupalLogout();
    $this->drupalGet($base . 'app.js');
    $this->assertSession()->statusCodeEquals(200);
    $node->setUnpublished()->save();
    foreach ([$base . 'app.js', 'scorm-player/' . $file->id() . '/play'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Editors without the permission can still edit the rest of the content.
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->drupalGet($node->toUrl('edit-form'));
    $this->submitForm(['title[0][value]' => 'Changed'], 'Save');
    $this->assertSession()->pageTextContains('Changed has been updated.');

    // After the content was deleted, cron removes the unpacked files.
    $directory = $this->container->get(PackageManager::class)->getPackage($file)['directory'];
    $this->assertDirectoryExists($directory);
    $node->delete();
    $this->container->get('cron')->run();
    $this->assertDirectoryDoesNotExist($directory);
  }

}
