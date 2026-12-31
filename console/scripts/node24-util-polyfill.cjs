const util = require('node:util');
if (typeof util.isRegExp !== 'function') util.isRegExp = (v) => v instanceof RegExp;
if (typeof util.isDate !== 'function') util.isDate = (v) => v instanceof Date;
if (typeof util.isError !== 'function') util.isError = (v) => v instanceof Error;
