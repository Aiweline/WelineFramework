<?php

namespace Weline\Theme\Minify\Js;

/**
 * JSMin.php - modified PHP implementation of Douglas Crockford's JSMin.
 *
 * <code>
 * $minifiedJs = JsMin::minify($js);
 * </code>
 *
 * This is a modified port of jsmin.c. Improvements:
 *
 * Does not choke on some regexp literals containing quote characters. E.g. /'/
 *
 * Spaces are preserved after some add/sub operators, so they are not mistakenly
 * converted to post-inc/dec. E.g. a + ++b -> a+ ++b
 *
 * Preserves multi-line comments that begin with /*!
 *
 * PHP 5 or higher is required.
 *
 * Permission is hereby granted to use this version of the library under the
 * same terms as jsmin.c, which has the following license:
 *
 * --
 * Copyright (c) 2002 Douglas Crockford  (www.crockford.com)
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies
 * of the Software, and to permit persons to whom the Software is furnished to do
 * so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * The Software shall be used for Good, not Evil.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 * --
 *
 * @package Weline\Theme\Minify\Js
 * @author Ryan Grove <ryan@wonko.com> (PHP port)
 * @author Steve Clay <steve@mrclay.org> (modifications + cleanup)
 * @author Andrea Giammarchi <http://www.3site.eu> (spaceBeforeRegExp)
 * @copyright 2002 Douglas Crockford <douglas@crockford.com> (jsmin.c)
 * @copyright 2008 Ryan Grove <ryan@wonko.com> (PHP port)
 * @license http://opensource.org/licenses/mit-license.php MIT License
 * @link http://code.google.com/p/jsmin-php/
 */
class JsMin {
    const ACTION_KEEP_A     = 1;
    const ACTION_DELETE_A   = 2;
    const ACTION_DELETE_A_B = 3;

    protected $a           = "\n";
    protected $b           = '';
    protected $input       = '';
    protected $inputIndex  = 0;
    protected $inputLength = 0;
    protected $lookAhead   = null;
    protected $output      = '';
    protected $lastByteOut  = '';
    protected $keptComment = '';
    /** @var list<string> */
    private array $templateLiterals = [];
    private string $templateSalt = '';

    /**
     * Minify Javascript.
     *
     * @param string $js Javascript to be minified
     *
     * @return string
     */
    public static function minify($js)
    {
        $jsmin = new JSMin($js);
        return $jsmin->min();
    }

    /**
     * @param string $input
     */
    public function __construct($input)
    {
        $this->input = $input;
    }

    /**
     * Perform minification, return result
     *
     * @return string
     */
    public function min()
    {
        // Template literals (including nested `${ `...` }` and tagged templates) are masked as
        // flat placeholder templates before Crockford token compression, then restored verbatim.
        // This keeps tagged-template adjacency and exact raw/cooked text while allowing the rest
        // of the file to be minified normally. Unbalanced input fails closed to the raw source.
        if ($this->output !== '') { // min already run
            return $this->output;
        }

        $mbIntEnc = null;
        if (function_exists('mb_strlen') && ((int)ini_get('mbstring.func_overload') & 2)) {
            $mbIntEnc = mb_internal_encoding();
            mb_internal_encoding('8bit');
        }

        if (isset($this->input[0]) && $this->input[0] === "\xef") {
            $this->input = substr($this->input, 3);
        }

        $this->input = str_replace("\r\n", "\n", $this->input);
        $maskedInput = $this->maskTemplateLiterals($this->input);
        if ($maskedInput === null) {
            return $this->input;
        }
        $this->input = $maskedInput;
        $this->inputLength = strlen($this->input);

        $this->action(self::ACTION_DELETE_A_B);

        while ($this->a !== null) {
            // determine next command
            $command = self::ACTION_KEEP_A; // default
            if ($this->isWhiteSpace($this->a)) {
                if (($this->lastByteOut === '+' || $this->lastByteOut === '-')
                        && ($this->b === $this->lastByteOut)) {
                    // Don't delete this space. If we do, the addition/subtraction
                    // could be parsed as a post-increment
                } elseif (! $this->isAlphaNum($this->b)) {
                    $command = self::ACTION_DELETE_A;
                }
            } elseif ($this->isLineTerminator($this->a)) {
                if ($this->isWhiteSpace($this->b)) {
                    $command = self::ACTION_DELETE_A_B;

                    // in case of mbstring.func_overload & 2, must check for null b,
                    // otherwise mb_strpos will give WARNING
                } elseif ($this->b === null
                          || (false === strpos('{[(+-!~#', $this->b)
                              && ! $this->isAlphaNum($this->b))) {
                    $command = self::ACTION_DELETE_A;
                }
            } elseif (! $this->isAlphaNum($this->a)) {
                if ($this->isWhiteSpace($this->b)
                    || ($this->isLineTerminator($this->b)
                        && (false === strpos('}])+-"\'`', $this->a)))) {
                    $command = self::ACTION_DELETE_A_B;
                }
            }
            $this->action($command);
        }
        $this->output = trim($this->output);

        if ($mbIntEnc !== null) {
            mb_internal_encoding($mbIntEnc);
        }
        return $this->restoreTemplateLiterals($this->output);
    }

    /**
     * Replace complete template literals with opaque single-token template literals so the
     * legacy character scanner never sees nested backticks, `${}` braces or embedded newlines.
     */
    private function maskTemplateLiterals(string $source): ?string
    {
        $this->templateLiterals = [];
        $this->templateSalt = substr(md5($source), 0, 10);
        $len = strlen($source);
        $i = 0;
        $out = '';
        $lastChar = '';

        while ($i < $len) {
            $c = $source[$i];
            if ($c === "'" || $c === '"') {
                $end = $this->skipQuotedLiteral($source, $i, $c);
                if ($end === null) {
                    return null;
                }
                $out .= substr($source, $i, $end - $i);
                $i = $end;
                $lastChar = $c;
                continue;
            }
            if ($c === '`') {
                $start = $i;
                if (!$this->consumeTemplateLiteral($source, $i)) {
                    return null;
                }
                $raw = substr($source, $start, $i - $start);
                $idx = count($this->templateLiterals);
                $this->templateLiterals[] = $raw;
                $out .= '`__WL_TMPL_' . $idx . '_' . $this->templateSalt . '__`';
                $lastChar = '`';
                continue;
            }
            if ($c === '/') {
                $next = $source[$i + 1] ?? '';
                if ($next === '/') {
                    $start = $i;
                    while ($i < $len && $source[$i] !== "\n") {
                        $i++;
                    }
                    $out .= substr($source, $start, $i - $start);
                    $lastChar = "\n";
                    continue;
                }
                if ($next === '*') {
                    $end = strpos($source, '*/', $i + 2);
                    if ($end === false) {
                        return null;
                    }
                    $out .= substr($source, $i, $end + 2 - $i);
                    $i = $end + 2;
                    $lastChar = ' ';
                    continue;
                }
                if ($this->canStartRegexAfter($lastChar, $out)) {
                    $end = $this->skipRegexLiteral($source, $i);
                    if ($end === null) {
                        return null;
                    }
                    $out .= substr($source, $i, $end - $i);
                    $i = $end;
                    $lastChar = '/';
                    continue;
                }
            }
            $out .= $c;
            if (!($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n")) {
                $lastChar = $c;
            }
            $i++;
        }

        return $out;
    }

    private function restoreTemplateLiterals(string $minified): string
    {
        if ($this->templateLiterals === []) {
            return $minified;
        }
        $salt = $this->templateSalt;
        $literals = $this->templateLiterals;
        $pattern = '/`__WL_TMPL_(\d+)_' . preg_quote($salt, '/') . '__`/';
        $restored = preg_replace_callback(
            $pattern,
            static fn(array $m): string => $literals[(int)$m[1]] ?? $m[0],
            $minified
        );

        return is_string($restored) ? $restored : $minified;
    }

    /**
     * Advance cursor past a complete template literal (including nested `${ ... }` expressions).
     * Cursor starts at the opening backtick and ends one byte after the closing backtick.
     */
    private function consumeTemplateLiteral(string $source, int &$i): bool
    {
        $len = strlen($source);
        if (($source[$i] ?? '') !== '`') {
            return false;
        }
        $i++;
        while ($i < $len) {
            $c = $source[$i];
            if ($c === '\\') {
                $i += 2;
                continue;
            }
            if ($c === '`') {
                $i++;
                return true;
            }
            if ($c === '$' && ($source[$i + 1] ?? '') === '{') {
                $i += 2;
                if (!$this->consumeInterpolation($source, $i)) {
                    return false;
                }
                continue;
            }
            $i++;
        }

        return false;
    }

    /**
     * Cursor starts just after `${` and ends one byte after the matching `}`.
     */
    private function consumeInterpolation(string $source, int &$i): bool
    {
        $len = strlen($source);
        $depth = 1;
        $lastChar = '{';
        $recent = '{';
        while ($i < $len) {
            $c = $source[$i];
            if ($c === "'" || $c === '"') {
                $end = $this->skipQuotedLiteral($source, $i, $c);
                if ($end === null) {
                    return false;
                }
                $recent = $c;
                $i = $end;
                $lastChar = $c;
                continue;
            }
            if ($c === '`') {
                if (!$this->consumeTemplateLiteral($source, $i)) {
                    return false;
                }
                $recent .= '`';
                $lastChar = '`';
                continue;
            }
            if ($c === '/') {
                $next = $source[$i + 1] ?? '';
                if ($next === '/') {
                    $i += 2;
                    while ($i < $len && $source[$i] !== "\n") {
                        $i++;
                    }
                    $lastChar = "\n";
                    continue;
                }
                if ($next === '*') {
                    $end = strpos($source, '*/', $i + 2);
                    if ($end === false) {
                        return false;
                    }
                    $i = $end + 2;
                    $lastChar = ' ';
                    continue;
                }
                if ($this->canStartRegexAfter($lastChar, $recent)) {
                    $end = $this->skipRegexLiteral($source, $i);
                    if ($end === null) {
                        return false;
                    }
                    $recent .= substr($source, $i, min(32, $end - $i));
                    $i = $end;
                    $lastChar = '/';
                    continue;
                }
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    $i++;
                    return true;
                }
            }
            if (!($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n")) {
                $lastChar = $c;
            }
            $recent = substr($recent . $c, -64);
            $i++;
        }

        return false;
    }

    private function skipQuotedLiteral(string $source, int $start, string $quote): ?int
    {
        $len = strlen($source);
        $i = $start + 1;
        while ($i < $len) {
            $c = $source[$i];
            if ($c === '\\') {
                $i += 2;
                continue;
            }
            if ($c === $quote) {
                return $i + 1;
            }
            $i++;
        }

        return null;
    }

    private function skipRegexLiteral(string $source, int $start): ?int
    {
        $len = strlen($source);
        $i = $start + 1;
        $inClass = false;
        while ($i < $len) {
            $c = $source[$i];
            if ($c === '\\') {
                $i += 2;
                continue;
            }
            if ($c === "\n") {
                return null;
            }
            if ($c === '[') {
                $inClass = true;
            } elseif ($c === ']') {
                $inClass = false;
            } elseif ($c === '/' && !$inClass) {
                $i++;
                while ($i < $len && ctype_alpha($source[$i])) {
                    $i++;
                }

                return $i;
            }
            $i++;
        }

        return null;
    }

    private function canStartRegexAfter(string $lastChar, string $prefixOutput): bool
    {
        if ($lastChar === '' || str_contains('(,=:[!&|?+-~*{;', $lastChar) || $lastChar === "\n") {
            return true;
        }
        if (preg_match('/([A-Za-z_]+)$/', rtrim($prefixOutput), $m)) {
            return in_array($m[1], ['return', 'typeof', 'case', 'in', 'of', 'delete', 'void', 'throw', 'new', 'yield', 'await', 'else', 'do'], true);
        }

        return false;
    }

    /**
     * ACTION_KEEP_A = Output A. Copy B to A. Get the next B.
     * ACTION_DELETE_A = Copy B to A. Get the next B.
     * ACTION_DELETE_A_B = Get the next B.
     *
     * @param int $command
     * @throws UnterminatedRegExpException|UnterminatedStringException
     */
    protected function action($command)
    {
        // make sure we don't compress "a + ++b" to "a+++b", etc.
        if ($command === self::ACTION_DELETE_A_B
            && $this->b === ' '
            && ($this->a === '+' || $this->a === '-')) {
            // Note: we're at an addition/substraction operator; the inputIndex
            // will certainly be a valid index
            if ($this->input[$this->inputIndex] === $this->a) {
                // This is "+ +" or "- -". Don't delete the space.
                $command = self::ACTION_KEEP_A;
            }
        }

        switch ($command) {
            case self::ACTION_KEEP_A: // 1
                $this->output .= $this->a;

                if ($this->keptComment) {
                    $this->output = rtrim($this->output, "\n");
                    $this->output .= $this->keptComment;
                    $this->keptComment = '';
                }

                $this->lastByteOut = $this->a;

                // fallthrough intentional
            case self::ACTION_DELETE_A: // 2
                $this->a = $this->b;
                if ($this->a === "'" || $this->a === '"' || $this->a === '`') { // string/template literal
                    $delimiter = $this->a;
                    $str = $this->a; // in case needed for exception
                    for(;;) {
                        $this->output .= $this->a;
                        $this->lastByteOut = $this->a;

                        $this->a = $this->get();
                        if ($this->a === $this->b) { // end quote
                            break;
                        }
                        if ($delimiter === '`' && $this->isLineTerminator($this->a)) {
                            // leave the newline
                        } elseif ($this->isEOF($this->a)) {
                            $byte = $this->inputIndex - 1;
                            throw new \Weline\Theme\Minify\Js\Exception\UnterminatedStringException(
                                "JSMin: Unterminated String at byte {$byte}: {$str}");
                        }
                        $str .= $this->a;
                        if ($this->a === '\\') {
                            $this->output .= $this->a;
                            $this->lastByteOut = $this->a;

                            $this->a = $this->get();
                            $str .= $this->a;
                        }
                    }
                }

                // fallthrough intentional
            case self::ACTION_DELETE_A_B: // 3
                $this->b = $this->next();
                if ($this->b === '/' && $this->isRegexpLiteral()) {
                    $this->output .= $this->a . $this->b;
                    $pattern = '/'; // keep entire pattern in case we need to report it in the exception
                    for(;;) {
                        $this->a = $this->get();
                        $pattern .= $this->a;
                        if ($this->a === '[') {
                            for(;;) {
                                $this->output .= $this->a;
                                $this->a = $this->get();
                                $pattern .= $this->a;
                                if ($this->a === ']') {
                                    break;
                                }
                                if ($this->a === '\\') {
                                    $this->output .= $this->a;
                                    $this->a = $this->get();
                                    $pattern .= $this->a;
                                }
                                if ($this->isEOF($this->a)) {
                                    throw new \Weline\Theme\Minify\Js\Exception\UnterminatedRegExpException(
                                        "JSMin: Unterminated set in RegExp at byte "
                                            . $this->inputIndex .": {$pattern}");
                                }
                            }
                        }

                        if ($this->a === '/') { // end pattern
                            break; // while (true)
                        } elseif ($this->a === '\\') {
                            $this->output .= $this->a;
                            $this->a = $this->get();
                            $pattern .= $this->a;
                        } elseif ($this->isEOF($this->a)) {
                            $byte = $this->inputIndex - 1;
                            throw new \Weline\Theme\Minify\Js\Exception\UnterminatedRegExpException(
                                "JSMin: Unterminated RegExp at byte {$byte}: {$pattern}");
                        }
                        $this->output .= $this->a;
                        $this->lastByteOut = $this->a;
                    }
                    $this->b = $this->next();
                }
            // end case ACTION_DELETE_A_B
        }
    }

    /**
     * @return bool
     */
    protected function isRegexpLiteral()
    {
        if (false !== strpos("(,=:[!&|?+-~*{;", $this->a)) {
            // we can't divide after these tokens
            return true;
        }

        // check if first non-ws token is "/" (see starts-regex.js)
        $length = strlen($this->output);
        if ($this->isWhiteSpace($this->a) || $this->isLineTerminator($this->a)) {
            if ($length < 2) { // weird edge case
                return true;
            }
        }

        // if the "/" follows a keyword, it must be a regexp, otherwise it's best to assume division

        $subject = $this->output . trim($this->a);
        if (!preg_match('/(?:case|else|in|return|typeof)$/', $subject, $m)) {
            // not a keyword
            return false;
        }

        // can't be sure it's a keyword yet (see not-regexp.js)
        $charBeforeKeyword = substr($subject, 0 - strlen($m[0]) - 1, 1);
        if ($this->isAlphaNum($charBeforeKeyword)) {
            // this is really an identifier ending in a keyword, e.g. "xreturn"
            return false;
        }

        // it's a regexp. Remove unneeded whitespace after keyword
        if ($this->isWhiteSpace($this->a) || $this->isLineTerminator($this->a)) {
            $this->a = '';
        }

        return true;
    }

    /**
     * Return the next character from stdin. Watch out for lookahead. If the character is a control character,
     * translate it to a space or linefeed.
     *
     * @return string
     */
    protected function get()
    {
        $c = $this->lookAhead;
        $this->lookAhead = null;
        if ($c === null) {
            // getc(stdin)
            if ($this->inputIndex < $this->inputLength) {
                $c = $this->input[$this->inputIndex];
                $this->inputIndex += 1;
            } else {
                $c = null;
            }
        }
        if ($c === "\r") {
            return "\n";
        }
        return $c;
    }

    /**
     * Does $a indicate end of input?
     *
     * @param string $a
     * @return bool
     */
    protected function isEOF($a)
    {
        return $a === null || $this->isLineTerminator($a);
    }

    /**
     * Get next char (without getting it). If is ctrl character, translate to a space or newline.
     *
     * @return string
     */
    protected function peek()
    {
        $this->lookAhead = $this->get();
        return $this->lookAhead;
    }

    /**
     * Return true if the character is a letter, digit, underscore, dollar sign, or non-ASCII character.
     *
     * @param string $c
     *
     * @return bool
     */
    protected function isAlphaNum($c)
    {
        return (preg_match('/^[a-z0-9A-Z_\\$\\\\]$/', $c) || ord($c) > 126);
    }

    /**
     * Consume a single line comment from input (possibly retaining it)
     */
    protected function consumeSingleLineComment()
    {
        $comment = '';
        while (true) {
            $get = $this->get();
            $comment .= $get;
            if ($this->isEOF($get)) {
                // if IE conditional comment
                if (preg_match('/^\\/@(?:cc_on|if|elif|else|end)\\b/', $comment)) {
                    $this->keptComment .= "/{$comment}";
                }
                return;
            }
        }
    }

    /**
     * Consume a multiple line comment from input (possibly retaining it)
     *
     * @throws UnterminatedCommentException
     */
    protected function consumeMultipleLineComment()
    {
        $this->get();
        $comment = '';
        for(;;) {
            $get = $this->get();
            if ($get === '*') {
                if ($this->peek() === '/') { // end of comment reached
                    $this->get();
                    if (0 === strpos($comment, '!')) {
                        // preserved by YUI Compressor
                        if (!$this->keptComment) {
                            // don't prepend a newline if two comments right after one another
                            $this->keptComment = "\n";
                        }
                        $this->keptComment .= "/*!" . substr($comment, 1) . "*/\n";
                    } else if (preg_match('/^@(?:cc_on|if|elif|else|end)\\b/', $comment)) {
                        // IE conditional
                        $this->keptComment .= "/*{$comment}*/";
                    }
                    return;
                }
            } elseif ($get === null) {
                throw new \Weline\Theme\Minify\Js\Exception\UnterminatedCommentException(
                    "JSMin: Unterminated comment at byte {$this->inputIndex}: /*{$comment}");
            }
            $comment .= $get;
        }
    }

    /**
     * Get the next character, skipping over comments. Some comments may be preserved.
     *
     * @return string
     */
    protected function next()
    {
        $get = $this->get();
        if ($get === '/') {
            switch ($this->peek()) {
                case '/':
                    $this->consumeSingleLineComment();
                    $get = "\n";
                    break;
                case '*':
                    $this->consumeMultipleLineComment();
                    $get = ' ';
                    break;
            }
        }
        return $get;
    }

    protected function isWhiteSpace($s) {
        // https://www.ecma-international.org/ecma-262/#sec-white-space
        return $s !== null && strpos(" \t\v\f", $s) !== false;
    }

    protected function isLineTerminator($s) {
        // https://www.ecma-international.org/ecma-262/#sec-line-terminators
        return $s !== null && strpos("\n\r", $s) !== false;
    }
}
