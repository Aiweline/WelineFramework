<?php
declare(strict_types=1);
namespace Weline\I18n\Test\Unit\Service;
use PHPUnit\Framework\TestCase;
final class CountryLocaleLifecycleIdempotenceTest extends TestCase
{
 public function testCompleteActivationDoesNotWriteOrInvalidate(): void
 {
  foreach (['activateLocale','activateCountry'] as $method) foreach (['complete','string-flags'] as $scenario) {
   $result=$this->runFixture($scenario,$method);
   foreach ($result['results'] as $pass) $this->assertNoMutation($pass);
  }
 }
 public function testActivationRepairsIncompleteDirectoriesThenBecomesIdempotent(): void
 {
  foreach (['activateLocale','activateCountry'] as $method) foreach (['missing-locals','stale-mirror','missing-country-flag','missing-iso','wrong-country','missing-country-name','missing-locale-name','blank-country-name','blank-locale-name','inactive'] as $scenario) {
   $result=$this->runFixture($scenario,$method);
   $first=$result['results'][0];
   // 库存时代设计契约：activateCountry 按 country_code 归集库存——错档（ZZ）行
   // 对 US 不可见，库存为空即拒绝并提示 setup:upgrade（不再回退盘上语言包）。
   // 错档修复面在 activateLocale（按区域码推导正确国家并纠正 country_code）。
   if ($scenario==='wrong-country' && $method==='activateCountry') {
    self::assertNotNull($first['error'],$scenario.' '.$method);
    self::assertStringContainsString('库存尚未就绪',$first['error'],$scenario.' '.$method);
    self::assertSame([],$first['writes'],$scenario.' '.$method);
    continue;
   }
   self::assertNull($first['error'],$scenario.' '.$method);
   self::assertNotEmpty($first['writes'],$scenario.' '.$method);
   self::assertSame([['action'=>'locale-catalog-changed','locale'=>null]],$first['calls'],$scenario.' '.$method);
   self::assertSame(1,$first['committed']);
   self::assertSame('US',$result['locale'][0]['country_code']);
   self::assertSame('ENG',$result['locale'][0]['iso3']);
   self::assertSame('flag',$result['country'][0]['flag']);
   // 三袋/笛卡尔时代契约：post-commit expandForInstalledLocale 用真实包数据切片
   // 展示名——locale_names/country_names 行数含笛卡尔扩展新增行，展示名以包数据
   // 为准（夹具 i18n mock 只供给 in-transaction 修复路径，扩张绕开 mock）。
   self::assertCount(3,$result['country_names'],$scenario.' '.$method);
   self::assertCount(4,$result['locale_names'],$scenario.' '.$method);
   foreach ($result['country_names'] as $name) self::assertNotSame('',trim((string)$name['display_name']),$scenario.' '.$method);
   foreach ($result['locale_names'] as $name) self::assertNotSame('',trim((string)$name['display_name']),$scenario.' '.$method);
   // 夹具修补面（display 'en' 行不受笛卡尔覆盖）：修复后必须回填非空展示名。
   $countryNameEn=null; foreach($result['country_names'] as $name) if($name['display_locale_code']==='en') $countryNameEn=$name['display_name'];
   self::assertSame('United States',$countryNameEn,$scenario.' '.$method);
   $localeNameEn=null; foreach($result['locale_names'] as $name) if($name['display_locale_code']==='en') $localeNameEn=$name['display_name'];
   self::assertSame('English',$localeNameEn,$scenario.' '.$method);
   self::assertNotEmpty($result['locals']);
   // 镜像不变式：code='en_US'（被激活实体）的行必须 1/1；code='zh_Hans_CN'
   // （无 Locale 实体行）的行 0/0——扩张插入行出生即带正确镜像标志，
   // 不再依赖二次激活修补（BUG：激活两轮才收敛的病根）。
   foreach($result['locals'] as $mirror) {
    if($mirror['code']==='en_US') {self::assertSame(1,(int)$mirror['is_install'],$scenario.' '.$method);self::assertSame(1,(int)$mirror['is_active'],$scenario.' '.$method);}
    else {self::assertSame(0,(int)$mirror['is_install'],$scenario.' '.$method);self::assertSame(0,(int)$mirror['is_active'],$scenario.' '.$method);}
   }
   // 幂等收敛：pass2 零写入零发布——修复产物必须满足全部完整性判据。
   $this->assertNoMutation($result['results'][1]);
  }
 }
 public function testFailedTransactionsDoNotCommitRepairsOrInvalidation(): void
 {
  // rollback：外层事务回滚吞噬全部修复写入——探针触发器同事务回滚，零痕迹。
  $result=$this->runFixture('rollback','activateLocale');
  foreach($result['results'] as $pass) {self::assertNotNull($pass['error']);self::assertSame(0,$pass['committed']);self::assertSame([],$pass['writes']);}
  self::assertSame([],$result['locals']);
  // changed-failure：post-commit 时代契约——修复已在生命周期事务提交（写入存活），
  // publication 自开独立事务失败只回滚其自身（probe_changes 不审计故 writes 不含），
  // afterCommit 桥不点火（committed=0）、错误冒泡。pass2 修复已收敛 changed=false
  // → 不再发布（publication 丢失是刻意的现行设计：发布失败不重试）。
  $result=$this->runFixture('changed-failure','activateLocale');
  $first=$result['results'][0];
  self::assertNotNull($first['error']);
  self::assertSame(0,$first['committed']);
  self::assertNotEmpty($first['writes'],'post-commit 时代修复写入不受 publication 失败牵连');
  self::assertNotEmpty($result['locals'],'修复产物已提交存活');
  foreach($result['locals'] as $mirror) {
   if($mirror['code']==='en_US') {self::assertSame(1,(int)$mirror['is_install']);self::assertSame(1,(int)$mirror['is_active']);}
  }
  $second=$result['results'][1];
  self::assertNull($second['error'],'pass2 修复收敛后 changed=false 不再走 publication');
  self::assertSame([],$second['writes']);
  self::assertSame([],$second['calls']);
  self::assertSame(0,$second['committed']);
 }
 private function assertNoMutation(array $pass):void
 {
  self::assertNull($pass['error']); self::assertSame([],$pass['writes']);self::assertSame([],$pass['calls']);self::assertSame(0,$pass['committed']);
  self::assertSame(1,$pass['result']['is_install']);self::assertSame(1,$pass['result']['is_active']);
 }
 private function runFixture(string $scenario,string $method):array
 {
  $fixture=dirname(__DIR__, 2) . '/fixtures/country-locale-lifecycle.php';
  $output=[];$status=0;
  exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture).' '.escapeshellarg($scenario).' '.escapeshellarg($method).' 2>&1',$output,$status);
  self::assertSame(0,$status,implode("\n",$output));
  $result=json_decode(implode("\n",$output),true,512,JSON_THROW_ON_ERROR);
  self::assertFalse($result['transaction_open']);return $result;
 }
}
