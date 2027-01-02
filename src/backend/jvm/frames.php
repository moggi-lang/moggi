<?php declare(strict_types=1);

namespace Moggi\Backend\Jvm;

use Moggi\Backend\Jvm\Classfile\ClassBuilder;
use Moggi\Backend\Jvm\Classfile\CodeBuilder;
use Moggi\Backend\Jvm\Classfile\ConstantPool;

require_once __DIR__ . '/classfile.php';

/**
 * Generate `moggi/rt/Frames`: two static `HashMap`s keyed by a host stack-trace
 * key `"<class>#<method>#<sourceLine>"`.
 *
 * `TABLE` maps the key to the pre-rendered `.mog` frame line the uncaught
 * report prints. `CALLSITES` maps the key to a ready serialized `callStack#`
 * line for user-visible call sites (library frames are omitted there), which
 * is what makes `getCallStack callStack` name real `.mog` call sites.
 *
 * JVM debug info carries the source line but neither the column nor the
 * project-relative path, so the compiler bakes those in at packaging time.
 * Values are pre-rendered, so the runtime needs no formatting or parsing.
 */
function buildFrames(array $rows): string
{
    $b = new ClassBuilder('moggi/rt/Frames');

    $table = [];
    $sites = [];
    foreach ($rows as $row) {
        if (! \is_array($row)) {
            continue;
        }
        $key = (string) ($row['key'] ?? '');
        $text = (string) ($row['text'] ?? '');
        if ($key === '' || $text === '') {
            continue;
        }
        if (! isset($table[$key])) {
            $table[$key] = $text;
        }
        if (isset($sites[$key])) {
            continue;
        }
        $path = (string) ($row['path'] ?? '');
        if (\preg_match('#^libraries/[^/]+/(?:src|vendor)/#', \str_replace('\\', '/', $path)) === 1) {
            continue;
        }
        $symbol = (string) ($row['symbol'] ?? '');
        $line = (int) ($row['line'] ?? 0);
        $col = (int) ($row['col'] ?? 0);
        $sites[$key] = "-\t-\t" . $symbol . "\t" . $path . "\t" . $line . "\t" . $col . "\n";
    }

    $b->addField('TABLE', 'Ljava/util/HashMap;', 0x000A);
    $b->addField('CALLSITES', 'Ljava/util/HashMap;', 0x000A);

    $tableEntries = [];
    foreach ($table as $key => $text) {
        $tableEntries[] = [$key, $text];
    }
    $siteEntries = [];
    foreach ($sites as $key => $line) {
        $siteEntries[] = [$key, $line];
    }

    $chunkSize = 500;
    $tableChunks = $tableEntries === [] ? [] : \array_chunk($tableEntries, $chunkSize);
    $siteChunks = $siteEntries === [] ? [] : \array_chunk($siteEntries, $chunkSize);

    $b->addMethod('<clinit>', '()V', 0x0008, 4, [], static function (CodeBuilder $c, ConstantPool $cp) use ($tableChunks, $siteChunks): void {
        $c->new_($cp->class_('java/util/HashMap'));
        $c->dup();
        $c->invokespecial($cp->methodRef('java/util/HashMap', '<init>', '()V'), 0, false);
        $c->putstatic($cp->fieldRef('moggi/rt/Frames', 'TABLE', 'Ljava/util/HashMap;'));
        $c->noteFrame([]);
        foreach ($tableChunks as $i => $_) {
            $c->invokestatic($cp->methodRef('moggi/rt/Frames', 'initTable' . $i, '()V'), 0, false);
        }

        $c->new_($cp->class_('java/util/HashMap'));
        $c->dup();
        $c->invokespecial($cp->methodRef('java/util/HashMap', '<init>', '()V'), 0, false);
        $c->putstatic($cp->fieldRef('moggi/rt/Frames', 'CALLSITES', 'Ljava/util/HashMap;'));
        $c->noteFrame([]);
        foreach ($siteChunks as $i => $_) {
            $c->invokestatic($cp->methodRef('moggi/rt/Frames', 'initSites' . $i, '()V'), 0, false);
        }
        $c->return_();
    });

    foreach ($tableChunks as $i => $chunk) {
        $b->addMethod('initTable' . $i, '()V', 0x000A, 3, [], static function (CodeBuilder $c, ConstantPool $cp) use ($chunk): void {
            foreach ($chunk as [$key, $text]) {
                $c->getstatic($cp->fieldRef('moggi/rt/Frames', 'TABLE', 'Ljava/util/HashMap;'));
                $c->ldc($cp->string_($key));
                $c->ldc($cp->string_($text));
                $c->invokevirtual(
                    $cp->methodRef('java/util/HashMap', 'put', '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;'),
                    2,
                    true,
                );
                $c->pop_();
            }
            $c->return_();
        });
    }

    foreach ($siteChunks as $i => $chunk) {
        $b->addMethod('initSites' . $i, '()V', 0x000A, 3, [], static function (CodeBuilder $c, ConstantPool $cp) use ($chunk): void {
            foreach ($chunk as [$key, $line]) {
                $c->getstatic($cp->fieldRef('moggi/rt/Frames', 'CALLSITES', 'Ljava/util/HashMap;'));
                $c->ldc($cp->string_($key));
                $c->ldc($cp->string_($line));
                $c->invokevirtual(
                    $cp->methodRef('java/util/HashMap', 'put', '(Ljava/lang/Object;Ljava/lang/Object;)Ljava/lang/Object;'),
                    2,
                    true,
                );
                $c->pop_();
            }
            $c->return_();
        });
    }

    $b->addMethod(
        'lookup',
        '(Ljava/lang/String;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Frames', 'TABLE', 'Ljava/util/HashMap;'));
            $c->aload(0);
            $c->invokevirtual(
                $cp->methodRef('java/util/HashMap', 'get', '(Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();
        }
    );

    $b->addMethod(
        'lookupCallSite',
        '(Ljava/lang/String;)Ljava/lang/String;',
        0x0009,
        4,
        ['java/lang/String'],
        static function (CodeBuilder $c, ConstantPool $cp): void {
            $c->getstatic($cp->fieldRef('moggi/rt/Frames', 'CALLSITES', 'Ljava/util/HashMap;'));
            $c->aload(0);
            $c->invokevirtual(
                $cp->methodRef('java/util/HashMap', 'get', '(Ljava/lang/Object;)Ljava/lang/Object;'),
                1,
                true,
            );
            $c->checkcast($cp->class_('java/lang/String'));
            $c->areturn();
        }
    );

    return $b->toBytes();
}
