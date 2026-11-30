/*
    This file is part of PRIMAL.

    PRIMAL is free software: you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.

    PRIMAL is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with PRIMAL.  If not, see <https://www.gnu.org/licenses/>.
*/

/*
The intent of this new executable is to replace prim_recv, prim_process and prim_send.  
With a large chunck of stuff now being in the DB, let work needs to be done here.
*/

#undef min
#undef max
#include <algorithm>
#include <atomic>
#include <map>
#include <glob.h>
#include <list>
#include <vector>
#include <string>
#include <iostream>
#include <fstream>
#include <sstream>
#include <filesystem>
#include <chrono>
#include <pstreams/pstream.h>
//#include <mysql/my_global.h>
#include <mysql/mysql.h>
#include <thread>
#include <future>
#include <chrono>
#include <mutex>
#include <dirent.h>
#include <math.h>

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <errno.h>
#include <mqueue.h>
#include <signal.h>
#include <netinet/in.h>
#include <arpa/inet.h>
#include <sys/stat.h>
#include <unistd.h>
#include <fcntl.h>
#include <spawn.h>
#include <sys/wait.h>
#define PCRE2_CODE_UNIT_WIDTH 8
#include <pcre2.h>
#include <stdexcept>
#include <system_error>

// PHI file encryption (envelope encryption with DB-sourced master key).
// Defining PRIMAL_WITH_MYSQL exposes the MySQL-backed MasterKeySession.
#define PRIMAL_WITH_MYSQL 1
#include "file_crypto.h"

namespace {
    volatile sig_atomic_t do_shutdown = 0;
    std::atomic<bool> shutdown_requested = false;
    static_assert( std::atomic<bool>::is_always_lock_free );
}

std::mutex mtx;
using namespace std;
using file_time_type = std::chrono::time_point<std::chrono::file_clock>;
namespace fs = std::filesystem;
std::vector<std::string > vecRCcon1;
std::vector<std::string > vecRCopt1;
std::vector<std::string > vecRCcon2;
std::vector<std::string > vecRCact1;

const std::string strVersionNum = "4.03.05";
const std::string strVersionDate = "2026-11-30";

//const std::string strProcChainType = "PRIMRCSEND";

//#include "prim_functions.h"

const std::string WHITESPACE = " \n\r\t\f\v";

// Trim from the start (in-place)
void ltrim(std::string &s) {
    size_t start = s.find_first_not_of(WHITESPACE);
    s.erase(0, start);
}

// Trim from the end (in-place)
void rtrim(std::string &s) {
    size_t end = s.find_last_not_of(WHITESPACE);
    if (end != std::string::npos) {
        s.erase(end + 1);
    } else {
        s.clear(); // String is entirely whitespace
    }
}

// Trim from both ends (in-place)
void trim(std::string &s) {
    rtrim(s);
    ltrim(s);
}

std::vector<int> vecPIDs;

struct my_msgbuf {
    long mtype;
    char mtext[200];
};

struct DataBase {
    std::string DBTYPE, DBNAME, DBUSER, DBPASS, DBHOST;
    int intDBPORT;
} mainDB;

struct PatientData {
    std::string strPName, strLastPName;
    std::string strPUID, strLastPUID;
    std::string strSEX, strLastSEX;
    std::string strMRN, strLastMRN;
    std::string strDOB, strLastDOB;
    std::string strPatientComments, strLastPatientComments;
    std::string strACCN, strLastACCN;
    std::string strMod, strLastMod;
    std::string strSIUID="NULL", strLastSIUID;
    std::string strStudyDate, strLastStudyDate;
    std::string strStartDate, strStudyTime;
    std::string strStudyDesc, strLastStudyDesc;
    time_t tmStartDT; //In seconds since Epoch
    time_t tmEndDT; //In seconds since Epoch
    std::string strEndDate;
    std::size_t intNumFiles, intLastNumFiles;
    std::size_t intEOS, intStartReceive=0;
    std::string strPath;
    std::string strDirName;
    std::string strRec;
    std::string strDest;
    std::string strStartRec, strLastStartRec;
    std::string strEndRec, strLastEndRec;
    std::size_t intIsError;
    std::string calledAETitle;
    std::string callingAETitle;
    std::string lastStudyInstanceUID;
    std::size_t intMoved=0, intLastMoved=0;
    std::string strRequestedProcedureID;
} pData;

std::string GetDate() {
    time_t t = time(0);
    struct tm * now = localtime( & t );
    std::string strDate;

    strDate = std::to_string(now->tm_year + 1900);
    strDate += "-";
    if ((now->tm_mon + 1) < 10) {
        strDate += "0";
        strDate += to_string(now->tm_mon + 1);
    } else {
        strDate += to_string(now->tm_mon + 1);
    }
    strDate += "-";
    if ((now->tm_mday) < 10) {
        strDate += "0";
        strDate += to_string(now->tm_mday);
    } else {
        strDate += to_string(now->tm_mday);
    }
    strDate += " ";
    if (now->tm_hour < 10) {
        strDate += "0";
        strDate += to_string(now->tm_hour);
    } else {
        strDate += to_string(now->tm_hour);
    }
    strDate += ":";
    if (now->tm_min < 10) {
        strDate += "0";
        strDate += to_string(now->tm_min);
    } else {
        strDate += to_string(now->tm_min);
    }
    strDate += ":";
    if (now->tm_sec < 10) {
        strDate += "0";
        strDate += to_string(now->tm_sec);
    } else {
        strDate += to_string(now->tm_sec);
    }
    return strDate;
}

std::string fSecToTime(int intSec) {
    std::string strReturn;
    int intDay, intHour, intMin;

    if (intSec < 60) {
        strReturn = std::to_string(intSec) + "s";
    } else if(intSec < 3600) {
        intMin = intSec / 60;
        intSec = intSec % 60;
        strReturn = std::to_string(intMin) + "m " + std::to_string(intSec) + "s";
    } else if(intSec < 86400) {
        intHour = intSec / 3600;
        intSec = intSec % 3600;
        intMin = intSec / 60;
        intSec = intSec % 60;
        strReturn = std::to_string(intHour) + "h " + std::to_string(intMin) + "m " + std::to_string(intSec) + "s";
    } else {
        intDay = intSec / 86400;
        intSec = intSec % 86400;
        intHour = intSec / 3600;
        intSec = intSec % 3600;
        intMin = intSec / 60;
        intSec = intSec % 60;
        strReturn = std::to_string(intDay) + "d " + std::to_string(intHour) + "h " + std::to_string(intMin) + "m " + std::to_string(intSec) + "s";
    }
    return strReturn;
}

std::string exec(const char* cmd) {
    std::array<char, 256> buffer;
    std::string result;
    //std::unique_ptr<FILE, decltype(&pclose)> pipe(popen(cmd, "r"), pclose);
    std::unique_ptr<FILE, void(*)(FILE*)> pipe(popen(cmd, "r"), [](FILE* f) { pclose(f); });
    if (!pipe) {
        throw std::runtime_error("popen() failed!");
    }
    while (fgets(buffer.data(), buffer.size(), pipe.get()) != nullptr) {
        result += buffer.data();
    }
    return result;
}

//Where dcmdump and dcmodify live.
#ifndef PRIM_DCMTK_BIN
#define PRIM_DCMTK_BIN "/home/dicom/bin"
#endif

//Run a program directly, without a shell, wait for it, and return its exit status.  Each argument
//reaches the program exactly as given, so quotes, $, backticks and backslashes in rule values are
//never interpreted.  stdout and stderr are both captured in strOutput.  Returns -1 if the program
//couldn't be started or didn't exit normally (strOutput then says why).
int fRunCommand(const std::vector<std::string>& vecArgs, std::string& strOutput) {
    strOutput.clear();
    if(vecArgs.empty()) {
        strOutput = "no command given";
        return -1;
    }
    int fds[2];
    if(pipe2(fds, O_CLOEXEC) != 0) {
        strOutput = "could not create a pipe: " + std::string(strerror(errno));
        return -1;
    }
    posix_spawn_file_actions_t actions;
    posix_spawn_file_actions_init(&actions);
    posix_spawn_file_actions_addopen(&actions, STDIN_FILENO, "/dev/null", O_RDONLY, 0);
    posix_spawn_file_actions_adddup2(&actions, fds[1], STDOUT_FILENO);
    posix_spawn_file_actions_adddup2(&actions, fds[1], STDERR_FILENO);
    std::vector<char*> vecArgv;
    for(const std::string& strArg : vecArgs) {
        vecArgv.push_back(const_cast<char*>(strArg.c_str()));
    }
    vecArgv.push_back(nullptr);
    pid_t pid = 0;
    int rc = posix_spawn(&pid, vecArgv[0], &actions, nullptr, vecArgv.data(), environ);
    posix_spawn_file_actions_destroy(&actions);
    close(fds[1]);
    if(rc != 0) {
        close(fds[0]);
        strOutput = "could not start " + vecArgs[0] + ": " + strerror(rc);
        return -1;
    }
    char buffer[4096];
    while(true) {
        ssize_t n = read(fds[0], buffer, sizeof(buffer));
        if(n > 0) {
            strOutput.append(buffer, n);
        } else if(n < 0 && errno == EINTR) {
            continue;
        } else {
            break;
        }
    }
    close(fds[0]);
    int status = 0;
    while(waitpid(pid, &status, 0) < 0) {
        if(errno != EINTR) {
            strOutput += "\nwaitpid failed: " + std::string(strerror(errno));
            return -1;
        }
    }
    if(WIFEXITED(status)) {
        return WEXITSTATUS(status);
    }
    strOutput += "\n" + vecArgs[0] + " was killed by signal " + std::to_string(WIFSIGNALED(status) ? WTERMSIG(status) : 0);
    return -1;
}

//First non-empty line of a program's output, for one-line log messages.
static std::string fFirstLine(const std::string& strText) {
    std::istringstream iss(strText);
    std::string strLine;
    while(std::getline(iss, strLine)) {
        trim(strLine);
        if(!strLine.empty()) {
            return strLine;
        }
    }
    return "(no output)";
}

std::string fDcmDump(std::string strTemp) {
    std::string strCMD, strReturn, strReadLine;

    strCMD="/home/dicom/bin/dcmdump " + strTemp;
    redi::ipstream proc(strCMD, redi::pstreams::pstdout);
    //while (std::getline(proc.err(), strReadLine))
    while (std::getline(proc, strReadLine))
        strReturn.append(strReadLine + "\n");
    return strReturn;
}

std::size_t fWriteLog(std::string strLogMessage, std::string strLogFile) {
    std::ofstream fpLogFile;
    std::string strLogDate=GetDate();
    fpLogFile.open(strLogFile, std::ios_base::app);
    //std::cout << strLogDate << "   " << strLogMessage << std::endl;
    fpLogFile << strLogDate << "   " << strLogMessage << std::endl;
    fpLogFile << std::flush;
    fpLogFile.close();
    return 0;
}

std::string fGetTagValue(std::string strTagID, std::string strDcmDump, std::size_t intType, std::size_t intOrder){
    std::size_t intFound, intEOL, intBracket, intBracketClose;
    std::string strReturn, strTemp, strTagType;

    if(intOrder == 1) {
        intFound = strDcmDump.find_last_of(strTagID);
    } else {
        intFound = strDcmDump.find(strTagID);
    }
    if(intFound != std::string::npos) {
        intEOL = strDcmDump.find("\n", intFound);
        strTemp = strDcmDump.substr(intFound, intEOL-intFound);
        //Need to determine tag type
        strTagType = strDcmDump.substr(intFound + 11, 2);
        intFound = strTemp.find("(no value available)");
        if(intFound == std::string::npos) {
            //std::cout << "Searching for " << strTagID << " found at " << intFound << " newline at " << intEOL << std::endl;
            //std::cout << strTagID << " : " << strTagType << std::endl;
            intBracket = strTemp.find("[");
            if(intBracket != std::string::npos) {
                //Use brackets to capture just the value
                strTemp = strTemp.substr(intBracket);
                intBracketClose = strTemp.find("]");
                strTemp = strTemp.substr(1, intBracketClose - 1);
                strReturn = strTemp;
            } else {
                //No brackets so gotta guess with spaces
                intBracketClose = strTemp.find_first_of(" ", 14);
                strTemp = strTemp.substr(14, intBracketClose - 14);
                strReturn = strTemp;
            }
            if(strTagType == "DA" && intType != 1) {
                //This is a date
                strTemp = strReturn.substr(0, 4) + "-" + strReturn.substr(4, 2) + "-" + strReturn.substr(6,2);
                strReturn = strTemp;
            } else if (strTagType == "TM" && intType != 1) {
                //This is a time
                strTemp = strReturn.substr(0,2) + ":" + strReturn.substr(2,2) + ":" + strReturn.substr(4,2);
                strReturn = strTemp;
            }
            //std::cout << "Returning "  << strReturn << std::endl;
        } else {
            strReturn="null";
        }
    } else {
        strReturn="null";
    }
    return strReturn;
}

int ReadDBConfFile() {
    // Load the DB config exactly once. The connection parameters do not change
    // at runtime, so loading once makes the global mainDB effectively immutable
    // after startup, which removes the data race between the receive/process/send
    // threads that all call this. std::call_once supplies the memory barriers so
    // every thread sees the fully-populated mainDB.
    static std::once_flag onceFlag;
    std::call_once(onceFlag, []() {
    std::string strLine, strKey, strValue;
    std::size_t intPOS, intStartPOS, intEndConf=0;
    std::ifstream infile("/etc/primal/primal.db", std::ifstream::in);

    while(!infile.eof() && intEndConf != 1)
    {
        getline(infile,strLine); // Saves the line in STRING.
        intPOS=strLine.find("=");
        if(intPOS!=std::string::npos) {
            strKey=strLine.substr(0,intPOS);
            strValue=strLine.substr(intPOS+1);
            //Remove leading space and tabs
            intStartPOS = strKey.find_first_not_of(" \t");
            if( string::npos != intStartPOS )
                strKey = strKey.substr( intStartPOS );
            intStartPOS = strKey.find_last_not_of(" \t");
            if( string::npos != intStartPOS )
                strKey = strKey.substr(0, intStartPOS + 1 );
            intStartPOS = strValue.find_first_not_of(" \t");
            if( string::npos != intStartPOS )
                strValue = strValue.substr( intStartPOS );
            intStartPOS = strValue.find_last_not_of(" \t");
            if( string::npos != intStartPOS )
                strValue = strValue.substr(0, intStartPOS + 1 );
            if (strKey.compare("DBTYPE") == 0) {
                mainDB.DBTYPE=strValue;
            } else if (strKey.compare("DBNAME") == 0) {
                mainDB.DBNAME=strValue;
            } else if (strKey.compare("DBUSER") == 0) {
                mainDB.DBUSER=strValue;
            } else if (strKey.compare("DBPASS") == 0) {
                mainDB.DBPASS=strValue;
            } else if (strKey.compare("DBHOST") == 0) {
                mainDB.DBHOST=strValue;
            } else if (strKey.compare("DBPORT") == 0) {
                mainDB.intDBPORT=atoi(strValue.c_str());
            }
        }
    }
    infile.close();
    });

    return 0;
}

// Centralized DB connection. Loads config (once), inits the handle, enables
// reconnect, and connects with the correct NULL-check ordering. Returns NULL on
// failure (the caller must handle it). strSchema empty => the main DB
// (mainDB.DBNAME); pass e.g. "mirth_primal" for the HL7 database.
MYSQL* connectMainDB(const std::string& strSchema, const std::string& strLogPrefix) {
    ReadDBConfFile();
    MYSQL* conn = mysql_init(NULL);
    if (!conn) {
        fWriteLog(strLogPrefix + "  MySQL Initilization failed.", "/var/log/primal/primal.log");
        return nullptr;
    }
    mysql_options(conn, MYSQL_OPT_RECONNECT, "1");
    const std::string strDB = strSchema.empty() ? mainDB.DBNAME : strSchema;
    if (!mysql_real_connect(conn, mainDB.DBHOST.c_str(), mainDB.DBUSER.c_str(),
                            mainDB.DBPASS.c_str(), strDB.c_str(), mainDB.intDBPORT, NULL, 0)) {
        fWriteLog(strLogPrefix + "  MySQL connection failed: " + std::string(mysql_error(conn)),
                  "/var/log/primal/primal.log");
        mysql_close(conn);
        return nullptr;
    }
    return conn;
}

int fStartReceivers() {
    std::string strLogMessage, strQuery, strRecID, strRecNum, strServer, strType, strPort, strDir, strLog, strLL, strAET, strTO, strProcDir, strProcLog, strOutDir, strRecCompLevel, strOutLog, strSentDir;
    std::string strHoldDir, strErrorDir, strDupe, strPassThr, strRetry, strCMD, strStatus, strReturn, strLine;
    int intNumRows;
    std::vector<int> vecTemp;

    MYSQL *mconnect;

    MYSQL_ROW row;
    MYSQL_RES *result;

    mconnect = connectMainDB("", "SRECV");
    if (!mconnect) {
        return -1;
    }

    strLogMessage="Starting the receive process.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    //Get list of running storescp processes before we start
    strCMD = "ps -ef|grep /home/dicom/bin/storescp|grep -v grep|tr -s \" \"|cut -d \" \" -f2";
    strReturn = exec(strCMD.c_str());
    std::istringstream isLine(strReturn);
    while (std::getline(isLine, strLine)) {
        if(!strLine.empty()) {
            vecTemp.push_back(atoi(strLine.c_str()));
        }
    }

    strQuery="SELECT * FROM conf_rec WHERE active = 1 AND conf_name NOT LIKE '!%';";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage="SRECV SQL Error: ";
        strLogMessage+=mysql_error(mconnect);
        strLogMessage+="\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
    result = mysql_store_result(mconnect);
    if(result) {
        intNumRows=mysql_num_rows(result);
        if(intNumRows > 0) {
            while((row = mysql_fetch_row(result))) {
                strRecID = row[0];
                strRecNum = row[1];
                strServer = row[2];
                strType = row[3];
                strPort = row[4];
                strDir = row[5];
                strLog = row[6];
                strLL = row[7];
                if(strLL == "1") {
                    strLL = "fatal";
                } else if(strLL == "2") {
                    strLL = "error";
                } else if(strLL == "3") {
                    strLL = "warn";
                } else if(strLL == "4") {
                    strLL = "info";
                } else if(strLL == "5") {
                    strLL = "debug";
                } else if(strLL == "6") {
                    strLL = "trace";
                } else {
                    strLL = "debug";
                }
                strAET = row[8];
                strTO = row[9];
                strProcDir = row[10];
                strProcLog = row[11];
                strOutDir = row[12];
                strRecCompLevel = row[13];
                strOutLog = row[14];
                strSentDir = row[15];
                strHoldDir = row[16];
                strErrorDir = row[17];
                strDupe = row[18];
                strPassThr = row[19];
                strRetry = row[20];
                strLogMessage = "SRECV  Starting to receive " + strRecNum + " from " + strServer + ".";
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                //Need to start the receive process.
                if(strType == "1") {
                    strCMD = "/home/dicom/bin/storescp --fork +cl " + strRecCompLevel + " -aet " + strAET + " -tos " + strTO + " -ll " + strLL + " -od " + strDir;
                    strCMD += " -ss " + strRecID + " -xf /home/dicom/bin/storescp.cfg Default -fe \".dcm\" -xcr \"/home/dicom/rec.bash \\\"#p " + strRecID + " #a #c #f\\\" >> /var/log/primal/rec.log 2>&1 \" " + strPort + " >> " + strLog + " 2>&1 &";
                    strLogMessage = "SRECV  " + strCMD;
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    strStatus = exec(strCMD.c_str());
                    //Get list of running storescp processes now and detect the one(s) we just started.
                    strCMD = "ps -ef|grep /home/dicom/bin/storescp|grep -v grep|tr -s \" \"|cut -d \" \" -f2";
                    strReturn = exec(strCMD.c_str());
                    std::istringstream isLine2(strReturn);
                    bool bFoundNew = false;
                    while (std::getline(isLine2, strLine)) {
                        strLine.erase(std::remove(strLine.begin(), strLine.end(), ' '), strLine.end());
                        if(!strLine.empty()) {
                            int intPID = atoi(strLine.c_str());
                            //A PID not in our known set is one we just started.  Record it AND add
                            //it to vecTemp so the next receiver in this loop doesn't re-detect it.
                            if(std::find(vecTemp.begin(), vecTemp.end(), intPID) == vecTemp.end()) {
                                vecPIDs.push_back(intPID);
                                vecTemp.push_back(intPID);
                                bFoundNew = true;
                                strLogMessage = "SRECV  Started new storescp process with PID: " + strLine;
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                        }
                    }
                    if(!bFoundNew) {
                        strLogMessage = "SRECV  WARN did not find a new PID for " + strRecNum + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                }
            }
        }
        mysql_free_result(result);
    }

    strLogMessage="SRECV  Finished the receive process.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    mysql_close(mconnect);
    mysql_thread_end();
    return 0;
}

int fRecShutdown() {
    std::string strLogMessage, strCMD;

    strLogMessage="Stopping the receive process.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    //Ask each storescp we started to stop gracefully first (SIGTERM) so it can
    //finish any in-flight association and close files cleanly.
    for (auto pid : vecPIDs) {
        strLogMessage = "Sending SIGTERM to storescp process with PID: " + std::to_string(pid);
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        strCMD = "kill -TERM " + std::to_string(pid) + " 2>/dev/null";
        exec(strCMD.c_str());
    }
    //Give them a few seconds to exit, then force-kill any that remain.
    std::this_thread::sleep_for(std::chrono::seconds(3));
    for (auto pid : vecPIDs) {
        //kill -0 tests existence; only SIGKILL if still alive.
        strCMD = "kill -0 " + std::to_string(pid) + " 2>/dev/null && kill -9 " + std::to_string(pid) + " 2>/dev/null";
        strLogMessage = "Ensuring storescp process with PID " + std::to_string(pid) + " is stopped.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        exec(strCMD.c_str());
    }
    strLogMessage="Finished stopping the processes.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    return 0;
}

static std::string fSqlEscape(MYSQL* mconnect, const std::string& strIn);

void fEndReceive() {
    std::string strLogMessage, strQuery, strID, strPUID, strFullPath, strServerName, strRecID, strDateTime, strThisFilename, strTemp3, strRawDCMdump, strSerIUID, strSerDesc, strModality, strSopIUID, strStudyDateTime;
    std::string strQuery2, strRecTimeout, strQuery3, strQuery4, strThisServerName, strProcDir;
    int intNumRows, intRecTimeout;
    std::vector<std::string> filenames;
    struct PatientData pData2;

    MYSQL *mconnect;

    MYSQL_ROW row, row2;
    MYSQL_RES *result, *result2;

    mconnect = connectMainDB("", "RECV");
    if (!mconnect) {
        return;
    }

    strThisServerName = exec("hostname");
    //Strip a trailing newline if present (guard against empty output).
    if (!strThisServerName.empty() && strThisServerName.back() == '\n')
        strThisServerName.pop_back();

    strLogMessage="Starting the end receive process.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    while(1) {
        strQuery = "SELECT id, puid, fullpath, servername, rec_id, tstartrec FROM receive WHERE complete = 0 AND servername = '" + strThisServerName + "';";
        mysql_query(mconnect, strQuery.c_str());
        if(*mysql_error(mconnect)) {
            strLogMessage="RECV  SQL Error: ";
            strLogMessage+=mysql_error(mconnect);
            strLogMessage+="\nQuery: " + strQuery + "\n";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        }
        result = mysql_store_result(mconnect);
        if(result) {
            intNumRows=mysql_num_rows(result);
            if(intNumRows > 0) {
                while((row = mysql_fetch_row(result))) {
                    strID = row[0];
                    strPUID = row[1];
                    strFullPath = row[2];
                    strServerName = row[3];
                    strRecID = row[4];
                    strDateTime = row[5];
                    //Get the timeout.  Clear first so a missing conf_rec row doesn't
                    //reuse the previous study's timeout / proc_dir values.
                    strRecTimeout.clear();
                    strProcDir.clear();
                    strQuery2="SELECT rec_time_out, proc_dir FROM conf_rec WHERE conf_rec_id = \"" + strRecID + "\" limit 1;";
                    mysql_query(mconnect, strQuery2.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="RECV  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="\nQuery: " + strQuery2 + "\n";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result2 = mysql_store_result(mconnect);
                    if(result2) {
                        while((row2 = mysql_fetch_row(result2))) {
                            strRecTimeout = row2[0];
                            strProcDir = row2[1];
                        }
                        mysql_free_result(result2);
                        result2 = NULL;
                    }
                    try {
                        intRecTimeout = stoi(strRecTimeout);
                    } catch (...) {
                        strLogMessage = strPUID + " RECV  Invalid timeout value, using default of 30 seconds.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        strLogMessage = strPUID + " RECV  Query: " + strQuery2;
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        intRecTimeout = 30;
                    }
                    //Let's see if the directory exists
                    if (!std::filesystem::exists(std::filesystem::path(strFullPath))) {
                        strLogMessage = strPUID + " RECV  Directory does not exist.  Setting receive to complete.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        strQuery3="UPDATE receive SET complete=1, tendrec=NOW(), rerror=1 WHERE puid = \"" + strPUID + "\";";
                        mysql_query(mconnect, strQuery3.c_str());
                        continue;
                    }
                    //First let's see if the time out has been reached.  Use the
                    //newest mtime among the study's files (not just the directory's
                    //own mtime), so a large final object still being written keeps
                    //the study "active" until it is fully received.
                    auto now = fs::file_time_type::clock::now();
                    std::chrono::seconds duration(intRecTimeout);
                    auto newest = fs::last_write_time(std::filesystem::path(strFullPath));
                    try {
                        for (const auto& entry : fs::directory_iterator(strFullPath)) {
                            if (entry.is_regular_file()) {
                                auto ft = fs::last_write_time(entry);
                                if (ft > newest) newest = ft;
                            }
                        }
                    } catch (const std::exception& e) {
                        strLogMessage = strPUID + " RECV  WARN scanning study directory: " + std::string(e.what());
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    if ((now - newest) > duration) {
                        strLogMessage = strPUID + " RECV  Ending receive";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        //Move the study into its own subdirectory of the receiver's processing
                        //directory: <proc_dir>/<PUID>.  fProcess looks for it there.
                        bool bMoved = false;
                        if(strProcDir.empty()) {
                            strLogMessage = strPUID + " RECV  Receiver " + strRecID + " has no proc_dir configured.  Cannot move study for processing.";
                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        } else {
                            fs::path fsRecPath(strFullPath);
                            fs::path fsProcPath = fs::path(strProcDir) / strPUID;
                            try {
                                fs::create_directories(strProcDir);
                                fs::rename(fsRecPath, fsProcPath);
                                bMoved = true;
                                strLogMessage = strPUID + " RECV  Moved " + fsRecPath.string() + " to " + fsProcPath.string();
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                //Keep image.ilocation pointing at the study's current folder.
                                strQuery3 = "UPDATE image SET ilocation = \"" + fSqlEscape(mconnect, fsProcPath.string()) + "\" WHERE puid = \"" + strPUID
                                          + "\" AND servername = \"" + fSqlEscape(mconnect, strServerName) + "\";";
                                mysql_query(mconnect, strQuery3.c_str());
                                if(*mysql_error(mconnect)) {
                                    strLogMessage = strPUID + " RECV  SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strQuery3 + "\n";
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                }
                            } catch (const std::exception& e) {
                                strLogMessage = strPUID + " RECV  Error moving " + fsRecPath.string() + " to " + fsProcPath.string() + ": " + e.what();
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                        }
                        //Only queue the study for processing if it is where fProcess will look.
                        if(bMoved) {
                            strQuery3="UPDATE receive SET complete=1, tendrec=NOW() WHERE puid = \"" + strPUID + "\";";
                        } else {
                            strQuery3="UPDATE receive SET complete=1, tendrec=NOW(), rerror=1 WHERE puid = \"" + strPUID + "\";";
                        }
                        mysql_query(mconnect, strQuery3.c_str());
                        if(*mysql_error(mconnect)) {
                            strLogMessage="RECV  SQL Error: ";
                            strLogMessage+=mysql_error(mconnect);
                            strLogMessage+="\nQuery: " + strQuery3 + "\n";
                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        }
                        if(bMoved) {
                            strQuery4="INSERT INTO process SET puid=\"" + strPUID + "\", servername=\"" + strServerName + "\", tstartproc=NOW(), complete=0;";
                            mysql_query(mconnect, strQuery4.c_str());
                            if(*mysql_error(mconnect)) {
                                strLogMessage="RECV  SQL Error: ";
                                strLogMessage+=mysql_error(mconnect);
                                strLogMessage+="\nQuery: " + strQuery4 + "\n";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                        }
                    } else {
                        strLogMessage = strPUID + " RECV  Not yet time to end receive.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                }
            }
            mysql_free_result(result);
            result = NULL;
        }
        if(do_shutdown) {
            mysql_thread_end();
            return;
        }
        std::this_thread::sleep_for(std::chrono::seconds(3));
    }
}

//User-entered rule patterns run through PCRE2, not std::regex.  std::regex can't bound its work:
//nested repeats such as "(a+)+b" backtrack exponentially and hang the thread, and long values
//overflow the stack and segfault.  PCRE2 keeps its backtracking on the heap and stops with an
//error after PRIM_REGEX_MATCH_LIMIT steps, so a bad rule fails instead of hanging or crashing.
const uint32_t PRIM_REGEX_MATCH_LIMIT = 1000000;

class PrimRegexError : public std::runtime_error {
public:
    using std::runtime_error::runtime_error;
};

//Compiled PCRE2 pattern.  Throws PrimRegexError for an invalid pattern, or when a match or
//replace hits the match/heap limit.  Not thread-safe: use one instance per thread.
class PrimRegex {
public:
    explicit PrimRegex(const std::string& strPattern) {
        int intErr = 0;
        PCRE2_SIZE errOffset = 0;
        code = pcre2_compile(reinterpret_cast<PCRE2_SPTR>(strPattern.data()), strPattern.size(), 0, &intErr, &errOffset, nullptr);
        if(!code) {
            throw PrimRegexError(fErrorText(intErr) + " at offset " + std::to_string(errOffset));
        }
        mctx = pcre2_match_context_create(nullptr);
        mdata = pcre2_match_data_create_from_pattern(code, nullptr);
        if(!mctx || !mdata) {
            fFree();
            throw PrimRegexError("out of memory");
        }
        pcre2_set_match_limit(mctx, PRIM_REGEX_MATCH_LIMIT);
    }
    ~PrimRegex() { fFree(); }
    PrimRegex(const PrimRegex&) = delete;
    PrimRegex& operator=(const PrimRegex&) = delete;

    //True if the pattern matches anywhere in strSubject; optionally returns the matched text and its offset.
    bool search(const std::string& strSubject, std::string* pstrMatch = nullptr, std::size_t* pPos = nullptr) {
        int rc = pcre2_match(code, reinterpret_cast<PCRE2_SPTR>(strSubject.data()), strSubject.size(), 0, 0, mdata, mctx);
        if(rc == PCRE2_ERROR_NOMATCH) {
            return false;
        }
        if(rc < 0) {
            throw PrimRegexError(fErrorText(rc));
        }
        PCRE2_SIZE* ovector = pcre2_get_ovector_pointer(mdata);
        if(pstrMatch) {
            *pstrMatch = strSubject.substr(ovector[0], ovector[1] - ovector[0]);
        }
        if(pPos) {
            *pPos = ovector[0];
        }
        return true;
    }

    //Replace every match.  In strReplacement, $1 or ${1} inserts a group, $0 the whole match, $$ a literal $.
    std::string replace(const std::string& strSubject, const std::string& strReplacement) {
        PCRE2_SIZE bufLen = strSubject.size() + strReplacement.size() + 64;
        std::string strOut;
        for(int intTry = 0; intTry < 2; intTry++) {
            strOut.resize(bufLen);
            PCRE2_SIZE outLen = bufLen;
            int rc = pcre2_substitute(code, reinterpret_cast<PCRE2_SPTR>(strSubject.data()), strSubject.size(), 0,
                                      PCRE2_SUBSTITUTE_GLOBAL | PCRE2_SUBSTITUTE_OVERFLOW_LENGTH, mdata, mctx,
                                      reinterpret_cast<PCRE2_SPTR>(strReplacement.data()), strReplacement.size(),
                                      reinterpret_cast<PCRE2_UCHAR*>(strOut.data()), &outLen);
            if(rc >= 0) {
                strOut.resize(outLen);
                return strOut;
            }
            if(rc != PCRE2_ERROR_NOMEMORY) {
                throw PrimRegexError(fErrorText(rc));
            }
            bufLen = outLen;  //Buffer too small: outLen now holds the size needed.
        }
        throw PrimRegexError("replacement result did not fit");
    }

private:
    pcre2_code* code = nullptr;
    pcre2_match_context* mctx = nullptr;
    pcre2_match_data* mdata = nullptr;

    void fFree() {
        pcre2_match_data_free(mdata);
        pcre2_match_context_free(mctx);
        pcre2_code_free(code);
        mdata = nullptr;
        mctx = nullptr;
        code = nullptr;
    }
    static std::string fErrorText(int intErr) {
        PCRE2_UCHAR buffer[256];
        int len = pcre2_get_error_message(intErr, buffer, sizeof(buffer));
        if(len < 0) {
            return "PCRE2 error " + std::to_string(intErr);
        }
        return std::string(reinterpret_cast<char*>(buffer), len);
    }
};

int fRuleTagTest(int intConf_proc_id) {
    std::string strLogMessage, strQuery, strCondValue, strCondTestValue, strActionValue, strActionTestValue, strCondTestResults, strActionTestResults;
    int intNumRows;

    MYSQL *mconnect;
    ReadDBConfFile();

    MYSQL_ROW row;
    MYSQL_RES *result;

    strLogMessage="RECV start rule tag test for conf_proc_id: " + std::to_string(intConf_proc_id);
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    mconnect=mysql_init(NULL);
    mysql_options(mconnect,MYSQL_OPT_RECONNECT,"1");
    if (!mconnect) {
        strLogMessage="RECV  MySQL Initilization failed.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return 1;
    }
    mconnect=mysql_real_connect(mconnect, mainDB.DBHOST.c_str(), mainDB.DBUSER.c_str(), mainDB.DBPASS.c_str(), mainDB.DBNAME.c_str(), mainDB.intDBPORT,NULL,0);
    if (!mconnect) {
        strLogMessage="RECV  MySQL connection failed.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return 1;
    }

    strQuery = "SELECT conf_value FROM config WHERE conf_name = 'test_rule_condition' limit 1;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage="RECV  SQL Error: ";
        strLogMessage+=mysql_error(mconnect);
        strLogMessage+="\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
    result = mysql_store_result(mconnect);
    if(result) {
        intNumRows=mysql_num_rows(result);
        if(intNumRows > 0) {
            row = mysql_fetch_row(result);
            strCondTestValue = row[0];
        }
    }
    strQuery = "SELECT proc_cond, proc_action_value FROM conf_proc WHERE conf_proc_id = " + std::to_string(intConf_proc_id) + " limit 1;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage="RECV  SQL Error: ";
        strLogMessage+=mysql_error(mconnect);
        strLogMessage+="\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
    result = mysql_store_result(mconnect);
    if(result) {
        intNumRows=mysql_num_rows(result);
        if(intNumRows > 0) {
            row = mysql_fetch_row(result);
            strCondValue = row[0];
            strActionValue = row[1];
        }
    }

    //The condition is user-entered.  An invalid pattern, or one that hits the match limit, is
    //reported back as the test result instead of crashing or hanging the server.
    std::unique_ptr<PrimRegex> pPattern;
    try {
        pPattern = std::make_unique<PrimRegex>(strCondValue);
    } catch(const PrimRegexError& e) {
        strCondTestResults = std::string("Invalid condition regex: ") + e.what();
        strActionTestResults = "Not run (invalid condition regex)";
    }
    if(pPattern) {
        try {
            std::string strMatched;
            std::size_t posMatch = 0;
            if(pPattern->search(strCondTestValue, &strMatched, &posMatch)) {
                strCondTestResults = strMatched + " at: " + std::to_string(posMatch);
            } else {
                strCondTestResults = "No match found";
            }
        } catch(const PrimRegexError& e) {
            strCondTestResults = std::string("Condition regex failed while matching: ") + e.what();
        }
        try {
            strActionTestResults = pPattern->replace(strCondTestValue, strActionValue);
        } catch(const PrimRegexError& e) {
            strActionTestResults = std::string("Action failed: ") + e.what();
        }
    }

    strLogMessage="RECV tag test results for conf_proc_id: " + std::to_string(intConf_proc_id) + "\n";
    strLogMessage+=" condition value to be tested: " + strCondTestValue + "\n";
    strLogMessage+=" condition rule value: " + strCondValue + "\n";
    strLogMessage+=" condition results: " + strCondTestResults + "\n";
    strLogMessage+=" action rule value: " + strActionValue + "\n";
    strLogMessage+=" action results: " + strActionTestResults + "\n";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    //Escape the results before putting them in SQL: regex error messages and matched text can contain quotes.
    auto fEscape = [mconnect](const std::string& strIn) {
        std::string strOut(strIn.size() * 2 + 1, '\0');
        strOut.resize(mysql_real_escape_string(mconnect, strOut.data(), strIn.c_str(), strIn.size()));
        return strOut;
    };
    strCondTestResults = fEscape(strCondTestResults);
    strActionTestResults = fEscape(strActionTestResults);

    strQuery = "INSERT INTO config SET conf_value = '" + strCondTestResults + "', conf_name = 'test_rule_condition_result' ON DUPLICATE KEY UPDATE conf_value = '" + strCondTestResults + "';";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage="RECV  SQL Error: ";
        strLogMessage+=mysql_error(mconnect);
        strLogMessage+="\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
    strQuery = "INSERT INTO config SET conf_value = '" + strActionTestResults + "', conf_name = 'test_rule_action_result' ON DUPLICATE KEY UPDATE conf_value = '" + strActionTestResults + "';";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage="RECV  SQL Error: ";
        strLogMessage+=mysql_error(mconnect);
        strLogMessage+="\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }

    strLogMessage="RECV finished rule tag test for conf_proc_id: " + std::to_string(intConf_proc_id);
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    return 0;
}

//Return column intCol of a MySQL row as a string; SQL NULL becomes "".
static std::string fRowStr(MYSQL_ROW row, int intCol) {
    return (row && row[intCol]) ? std::string(row[intCol]) : std::string();
}

//One processing rule from conf_proc, prepared once per study before the files are looped over.
struct ProcRule {
    int intId = 0;
    std::string strName, strType, strTag, strOperator, strCond, strAction, strActionValue;
    int intOrder = 0;
    int intDest = 0;
    bool bGlobal = false;                   //Belongs to the !Global! receiver.
    std::string strTagKey;                  //Tag rules: "(gggg,eeee)" in lowercase, as dcmdump prints it.
    std::unique_ptr<PrimRegex> pRegexCond;  //Tag rules: the compiled condition.
    bool bUsable = true;                    //False if the rule can't run (no tag, bad regex); logged once.
};

//Load the active rules for a receiver, plus the active !Global! rules, in the order they run:
//global rules first, then the receiver's own, each by proc_order.  Tag rules get their tag key and
//condition regex prepared here, so a bad rule is reported once per study instead of once per file.
std::vector<ProcRule> fLoadRules(MYSQL* mconnect, const std::string& strRecID, const std::string& strPUID) {
    std::vector<ProcRule> vecRules;
    std::string strLogMessage;
    std::string strQuery = "SELECT p.conf_proc_id, p.proc_name, p.proc_type, p.proc_tag, p.proc_operator, p.proc_cond, "
                           "p.proc_action, p.proc_action_value, p.proc_order, p.proc_dest, (r.conf_name = '!Global!') "
                           "FROM conf_proc p JOIN conf_rec r ON r.conf_rec_id = p.conf_rec_id "
                           "WHERE p.active = 1 AND (p.conf_rec_id = " + strRecID + " OR r.conf_name = '!Global!') "
                           "ORDER BY (r.conf_name = '!Global!') DESC, p.proc_order, p.conf_proc_id;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        strLogMessage = strPUID + " PROC SQL Error: ";
        strLogMessage += mysql_error(mconnect);
        strLogMessage += "\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return vecRules;
    }
    MYSQL_RES* result = mysql_store_result(mconnect);
    if(!result) {
        return vecRules;
    }
    MYSQL_ROW row;
    while((row = mysql_fetch_row(result))) {
        ProcRule rule;
        try {
            rule.intId = std::stoi(fRowStr(row, 0));
            rule.intOrder = std::stoi(fRowStr(row, 8));
            rule.intDest = fRowStr(row, 9).empty() ? 0 : std::stoi(fRowStr(row, 9));
        } catch(const std::exception&) {
            strLogMessage = strPUID + " PROC rule id '" + fRowStr(row, 0) + "' has a non-numeric id, order or destination.  Skipping rule.";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            continue;
        }
        rule.strName = fRowStr(row, 1);
        rule.strType = fRowStr(row, 2);
        rule.strTag = fRowStr(row, 3);
        rule.strOperator = fRowStr(row, 4);
        rule.strCond = fRowStr(row, 5);
        rule.strAction = fRowStr(row, 6);
        rule.strActionValue = fRowStr(row, 7);
        rule.bGlobal = (fRowStr(row, 10) == "1");

        if(rule.strType == "tag") {
            trim(rule.strTag);
            if(rule.strTag.empty() || rule.strTag == "null") {
                strLogMessage = strPUID + " PROC " + rule.strName + " does not have a tag specified.  Skipping rule.";
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                rule.bUsable = false;
            } else {
                rule.strTagKey = "(" + rule.strTag + ")";
                std::transform(rule.strTagKey.begin(), rule.strTagKey.end(), rule.strTagKey.begin(), [](unsigned char c) { return std::tolower(c); });
                //An invalid pattern throws PrimRegexError; uncaught, that would end the server.
                try {
                    rule.pRegexCond = std::make_unique<PrimRegex>(rule.strCond);
                } catch(const PrimRegexError& e) {
                    strLogMessage = strPUID + " PROC " + rule.strName + " has an invalid condition regex '" + rule.strCond + "': " + e.what() + ".  Skipping rule.";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    rule.bUsable = false;
                }
            }
        }
        vecRules.push_back(std::move(rule));
    }
    mysql_free_result(result);
    return vecRules;
}

//Find a top-level element in dcmdump output and return its value.  Only the first line that
//starts with strTagKey ("(gggg,eeee)", lowercase) is used; elements nested in sequences are
//indented by dcmdump and never match.  Returns false if the tag isn't there.
//  (0010,0010) PN [DOE^JOHN]              #   8, 1 PatientName   -> DOE^JOHN
//  (0028,0010) US 512                     #   2, 1 Rows          -> 512
//  (0010,0030) DA (no value available)    #   0, 0 PatientBirthDate -> ""
bool fGetTopLevelTagValue(const std::string& strDump, const std::string& strTagKey, std::string& strTagValue) {
    std::istringstream issDump(strDump);
    std::string strLine, strTagLine;
    bool bTagFound = false;
    while(std::getline(issDump, strLine)) {
        if(!strLine.empty() && strLine.back() == '\r') {
            strLine.pop_back();
        }
        if(strLine.compare(0, strTagKey.size(), strTagKey) == 0) {
            strTagLine = strLine;
            bTagFound = true;
            break;
        }
    }
    strTagValue.clear();
    if(!bTagFound) {
        return false;
    }
    std::size_t posOpen = strTagLine.find('[');
    std::size_t posClose = strTagLine.rfind(']');
    if(posOpen != std::string::npos && posClose != std::string::npos && posClose > posOpen) {
        strTagValue = strTagLine.substr(posOpen + 1, posClose - posOpen - 1);
    } else {
        //Unbracketed (numeric/binary) values sit between "(gggg,eeee) VR " and the " #" comment.
        std::size_t posStart = std::min(strTagKey.size() + 4, strTagLine.size());
        std::size_t posHash = strTagLine.rfind(" #");
        if(posHash == std::string::npos || posHash < posStart) {
            posHash = strTagLine.size();
        }
        strTagValue = strTagLine.substr(posStart, posHash - posStart);
        trim(strTagValue);
        if(strTagValue == "(no value available)") {
            strTagValue.clear();
        }
    }
    return true;
}

//Rule functions work on one file.  They return 1 if they changed the file (so its dcmdump output
//must be refreshed before the next rule), 0 if not, and -1 on an error.

int fRuleTag(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath, const std::string& strDump) {
    std::string strLogMessage, strTagValue;
    const std::string strFilename = filePath.filename().string();

    if(!fGetTopLevelTagValue(strDump, rule.strTagKey, strTagValue)) {
        strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " does not contain the specified tag.  Skipping.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return 0;
    }
    //A valid pattern can still fail while matching (it hit the match or heap limit,
    //e.g. "(a+)+b"), so treat that as an error for this file.
    bool bCondMatch = false;
    try {
        bCondMatch = rule.pRegexCond->search(strTagValue);
    } catch(const PrimRegexError& e) {
        strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " condition regex '" + rule.strCond + "' failed while matching: " + e.what() + ".  Skipping.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return -1;
    }
    if(!bCondMatch) {
        strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " value '" + strTagValue + "' does not match condition.  Skipping.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return 0;
    }
    strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " value '" + strTagValue + "' matches condition.  Processing.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    if(rule.strAction == "7") {
        //Modify.  The real work starts here.  Let's modify the tag.  dcmodify is run without a
        //shell, so the action value reaches it exactly as entered.
        std::string strOutput;
        std::vector<std::string> vecArgs = { std::string(PRIM_DCMTK_BIN) + "/dcmodify", "-nb", "-m",
                                             "(" + rule.strTag + ")=" + rule.strActionValue, filePath.string() };
        int intExit = fRunCommand(vecArgs, strOutput);
        if(!strOutput.empty()) {
            fWriteLog(strPUID + " " + filePath.string() + "\n" + strOutput, "/var/log/primal/dcmodify.log");
        }
        if(intExit != 0) {
            strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " dcmodify failed (exit " + std::to_string(intExit) + "): " + fFirstLine(strOutput);
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            return -1;
        }
        strLogMessage = strPUID + " PROC " + rule.strName + " file " + strFilename + " set (" + rule.strTag + ") to '" + rule.strActionValue + "'.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return 1;
    }
    strLogMessage = strPUID + " PROC " + rule.strName + " has an action of " + rule.strAction + " which is not supported.  Skipping.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    return 0;
}

int fRuleDate(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath) {
    (void) strPUID;
    (void) rule;
    (void) filePath;
    return 0;
}

int fRuleTime(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath) {
    (void) strPUID;
    (void) rule;
    (void) filePath;
    return 0;
}

int fRuleDateTime(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath) {
    (void) strPUID;
    (void) rule;
    (void) filePath;
    return 0;
}

int fRuleScript(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath) {
    (void) strPUID;
    (void) rule;
    (void) filePath;
    return 0;
}

int fRuleHL7(const std::string& strPUID, const ProcRule& rule, const fs::path& filePath) {
    (void) strPUID;
    (void) rule;
    (void) filePath;
    return 0;
}

//Run a query whose result isn't needed, logging any SQL error.
static void fProcQuery(MYSQL* mconnect, const std::string& strQuery) {
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        std::string strLogMessage = "PROC SQL Error: ";
        strLogMessage += mysql_error(mconnect);
        strLogMessage += "\nQuery: " + strQuery + "\n";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
}

//The PUID is "<conf_rec_id>_<YYYYMMDD>_<HHMMSSmmm>" (storescp -ss <conf_rec_id>), so the receiver
//is everything before the first '_'.  Returns "" if the PUID doesn't start with a number.
static std::string fRecIdFromPUID(const std::string& strPUID) {
    std::size_t posSep = strPUID.find('_');
    std::string strRecID = (posSep == std::string::npos) ? std::string() : strPUID.substr(0, posSep);
    if(strRecID.empty() || !std::all_of(strRecID.begin(), strRecID.end(), [](unsigned char c) { return std::isdigit(c); })) {
        return std::string();
    }
    return strRecID;
}

//Escape a value for use inside a quoted SQL string.
static std::string fSqlEscape(MYSQL* mconnect, const std::string& strIn) {
    std::string strOut(strIn.size() * 2 + 1, '\0');
    strOut.resize(mysql_real_escape_string(mconnect, strOut.data(), strIn.c_str(), strIn.size()));
    return strOut;
}

//A receiver's configured directories and active flag, from conf_rec.
struct RecDirs {
    std::string strProcDir;     //Studies being processed (and ones that failed processing).
    std::string strOutDir;      //Processed studies waiting to be sent.
    std::string strSentDir;     //Studies whose sends have all finished.
    std::string strActive;
};

//Load a receiver's RecDirs.  Returns false (and logs why) if the receiver isn't there or the query fails.
static bool fGetRecDirs(MYSQL* mconnect, const std::string& strRecID, const std::string& strPUID, const std::string& strPrefix, RecDirs& dirs) {
    std::string strQuery = "SELECT proc_dir, out_dir, sent_dir, active FROM conf_rec WHERE conf_rec_id = " + strRecID + " LIMIT 1;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        fWriteLog(strPUID + " " + strPrefix + " SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strQuery + "\n", "/var/log/primal/primal.log");
        return false;
    }
    bool bFound = false;
    MYSQL_RES* result = mysql_store_result(mconnect);
    if(result) {
        MYSQL_ROW row = mysql_fetch_row(result);
        if(row) {
            bFound = true;
            dirs.strProcDir = fRowStr(row, 0);
            dirs.strOutDir = fRowStr(row, 1);
            dirs.strSentDir = fRowStr(row, 2);
            dirs.strActive = fRowStr(row, 3);
            trim(dirs.strProcDir);
            trim(dirs.strOutDir);
            trim(dirs.strSentDir);
        }
        mysql_free_result(result);
    }
    if(!bFound) {
        fWriteLog(strPUID + " " + strPrefix + " Receiver " + strRecID + " is not in conf_rec.", "/var/log/primal/primal.log");
    }
    return bFound;
}

//Move one directory.  Uses rename(); if source and target are on different filesystems (EXDEV),
//copies the tree and then removes the source.
static bool fMoveDir(const fs::path& fromPath, const fs::path& toPath, std::string& strError) {
    std::error_code ec;
    fs::rename(fromPath, toPath, ec);
    if(!ec) {
        return true;
    }
    if(ec != std::errc::cross_device_link) {
        strError = ec.message();
        return false;
    }
    fs::copy(fromPath, toPath, fs::copy_options::recursive, ec);
    if(ec) {
        strError = "copy across filesystems failed: " + ec.message();
        fs::remove_all(toPath, ec);
        return false;
    }
    fs::remove_all(fromPath, ec);
    if(ec) {
        strError = "copied, but could not remove the original: " + ec.message();
        return false;
    }
    return true;
}

//Move a study folder (<PUID>) and any per-destination copies (<PUID>.<dest>) from one directory to
//another, all or nothing: nothing moves if a target already exists, and if a move fails part way
//the ones already moved are moved back.  Then point the study's image.ilocation rows at the new
//<PUID> folder, and any send.slocation that pointed at a moved folder at its new place.
//Returns false (and logs why) on any failure.
static bool fMoveStudyDirs(MYSQL* mconnect, const std::string& strPUID, const std::string& strServerName,
                           const std::string& strFromDir, const std::string& strToDir, const std::string& strPrefix) {
    std::error_code ec;
    fs::create_directories(strToDir, ec);
    if(ec) {
        fWriteLog(strPUID + " " + strPrefix + " Cannot create " + strToDir + ": " + ec.message(), "/var/log/primal/primal.log");
        return false;
    }
    std::vector<fs::path> vecToMove;
    for(const auto& entry : fs::directory_iterator(strFromDir, ec)) {
        const std::string strName = entry.path().filename().string();
        if(entry.is_directory() && (strName == strPUID || strName.rfind(strPUID + ".", 0) == 0)) {
            vecToMove.push_back(entry.path());
        }
    }
    if(ec) {
        fWriteLog(strPUID + " " + strPrefix + " Cannot read " + strFromDir + ": " + ec.message(), "/var/log/primal/primal.log");
        return false;
    }
    if(vecToMove.empty()) {
        fWriteLog(strPUID + " " + strPrefix + " Nothing to move: no " + strPUID + " folder in " + strFromDir + ".", "/var/log/primal/primal.log");
        return false;
    }
    for(const fs::path& fromPath : vecToMove) {
        fs::path toPath = fs::path(strToDir) / fromPath.filename();
        if(fs::exists(toPath)) {
            fWriteLog(strPUID + " " + strPrefix + " Not moving: " + toPath.string() + " already exists.", "/var/log/primal/primal.log");
            return false;
        }
    }
    std::vector<std::pair<fs::path, fs::path>> vecMoved;
    for(const fs::path& fromPath : vecToMove) {
        fs::path toPath = fs::path(strToDir) / fromPath.filename();
        std::string strError;
        if(!fMoveDir(fromPath, toPath, strError)) {
            fWriteLog(strPUID + " " + strPrefix + " Failed to move " + fromPath.string() + " to " + toPath.string() + ": " + strError, "/var/log/primal/primal.log");
            for(auto it = vecMoved.rbegin(); it != vecMoved.rend(); ++it) {
                std::string strUndoError;
                if(!fMoveDir(it->second, it->first, strUndoError)) {
                    fWriteLog(strPUID + " " + strPrefix + " Could not move " + it->second.string() + " back: " + strUndoError, "/var/log/primal/primal.log");
                }
            }
            return false;
        }
        vecMoved.emplace_back(fromPath, toPath);
        fWriteLog(strPUID + " " + strPrefix + " Moved " + fromPath.string() + " to " + toPath.string() + ".", "/var/log/primal/primal.log");
    }
    //Keep send.slocation pointing at each destination's folder (only rows that pointed at a moved folder).
    for(const auto& moved : vecMoved) {
        std::string strSendQuery = "UPDATE send SET slocation = \"" + fSqlEscape(mconnect, moved.second.string()) + "\" WHERE puid = \"" + strPUID
                                 + "\" AND servername = \"" + fSqlEscape(mconnect, strServerName) + "\" AND slocation = \"" + fSqlEscape(mconnect, moved.first.string()) + "\";";
        mysql_query(mconnect, strSendQuery.c_str());
        if(*mysql_error(mconnect)) {
            fWriteLog(strPUID + " " + strPrefix + " SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strSendQuery + "\n", "/var/log/primal/primal.log");
        }
    }
    //Keep image.ilocation pointing at the study's current folder (copies have no image rows).
    std::string strNewLocation = (fs::path(strToDir) / strPUID).string();
    std::string strQuery = "UPDATE image SET ilocation = \"" + fSqlEscape(mconnect, strNewLocation) + "\" WHERE puid = \"" + strPUID
                         + "\" AND servername = \"" + fSqlEscape(mconnect, strServerName) + "\";";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        fWriteLog(strPUID + " " + strPrefix + " SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strQuery + "\n", "/var/log/primal/primal.log");
    }
    return true;
}

//One of a receiver's send destinations (conf_send).
struct SendDest {
    int intId = 0;
    std::string strName;
    bool bActive = true;
};

//All of a receiver's destinations, active or not, in send_order.  Returns false on an SQL error.
static bool fLoadDestinations(MYSQL* mconnect, const std::string& strRecID, const std::string& strPUID, std::vector<SendDest>& vecDests) {
    vecDests.clear();
    std::string strQuery = "SELECT conf_send_id, send_name, active FROM conf_send WHERE conf_rec_id = " + strRecID + " ORDER BY send_order, conf_send_id;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        fWriteLog(strPUID + " PROC SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strQuery + "\n", "/var/log/primal/primal.log");
        return false;
    }
    MYSQL_RES* result = mysql_store_result(mconnect);
    if(result) {
        MYSQL_ROW row;
        while((row = mysql_fetch_row(result))) {
            SendDest dest;
            try {
                dest.intId = std::stoi(fRowStr(row, 0));
            } catch(const std::exception&) {
                continue;
            }
            dest.strName = fRowStr(row, 1);
            dest.bActive = (fRowStr(row, 2) != "0");   //fSend treats only "0" as inactive.
            vecDests.push_back(dest);
        }
        mysql_free_result(result);
    }
    return true;
}

//The .dcm files in a study folder (storescp writes them with -fe ".dcm"), in a stable order.
static std::vector<fs::path> fListDcmFiles(const fs::path& dirPath) {
    std::vector<fs::path> vecFiles;
    for(const auto& entry : fs::directory_iterator(dirPath)) {
        if(!entry.is_regular_file()) {
            continue;
        }
        std::string strExt = entry.path().extension().string();
        std::transform(strExt.begin(), strExt.end(), strExt.begin(), [](unsigned char c) { return std::tolower(c); });
        if(strExt == ".dcm") {
            vecFiles.push_back(entry.path());
        }
    }
    std::sort(vecFiles.begin(), vecFiles.end());
    return vecFiles;
}

//Run rules, in the order given, on every .dcm file in one folder.  A rule that fails on any file
//(dcmdump or dcmodify failed, regex hit its limit) makes this return false; the remaining files
//and rules still run, so every problem is in the log.
static bool fApplyRules(const std::string& strPUID, const fs::path& dirPath, const std::vector<const ProcRule*>& vecRules) {
    std::string strLogMessage;
    std::vector<fs::path> vecFiles = fListDcmFiles(dirPath);
    strLogMessage = strPUID + " PROC Applying " + std::to_string(vecRules.size()) + " rule(s) to " + std::to_string(vecFiles.size()) + " file(s) in " + dirPath.string();
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    bool bAllOK = true;
    for(const fs::path& filePath : vecFiles) {
        const std::string strFilename = filePath.filename().string();
        //dcmdump each file once, and again only after a rule changes it.
        std::string strDump;
        bool bDumpCurrent = false;
        bool bDumpFailed = false;
        for(const ProcRule* pRule : vecRules) {
            const ProcRule& rule = *pRule;
            if(!rule.bUsable) {
                continue;
            }
            int intReturn = 0;
            if(rule.strType == "tag") {
                if(bDumpFailed) {
                    continue;   //Already logged; tag rules can't run on this file.
                }
                if(!bDumpCurrent) {
                    std::string strOutput;
                    int intExit = fRunCommand({ std::string(PRIM_DCMTK_BIN) + "/dcmdump", "+L", filePath.string() }, strOutput);
                    if(intExit != 0) {
                        strLogMessage = strPUID + " PROC file " + strFilename + " dcmdump failed (exit " + std::to_string(intExit) + "): " + fFirstLine(strOutput) + "  Tag rules skipped for this file.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        bDumpFailed = true;
                        bAllOK = false;
                        continue;
                    }
                    strDump = std::move(strOutput);
                    bDumpCurrent = true;
                }
                intReturn = fRuleTag(strPUID, rule, filePath, strDump);
            } else if(rule.strType == "date") {
                intReturn = fRuleDate(strPUID, rule, filePath);
            } else if(rule.strType == "time") {
                intReturn = fRuleTime(strPUID, rule, filePath);
            } else if(rule.strType == "datetime") {
                intReturn = fRuleDateTime(strPUID, rule, filePath);
            } else if(rule.strType == "script") {
                intReturn = fRuleScript(strPUID, rule, filePath);
            } else if(rule.strType == "hl7") {
                intReturn = fRuleHL7(strPUID, rule, filePath);
            } else {
                strLogMessage = strPUID + " PROC " + rule.strName + " unknown processing type: '" + rule.strType + "'";
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            }
            if(intReturn == 1) {
                bDumpCurrent = false;
            } else if(intReturn < 0) {
                bAllOK = false;
            }
        }
    }
    return bAllOK;
}

//Would any of these rules change a file in this folder?  Checks each Modify (action 7) tag rule's
//condition against every file as it is now.  This is exact: within a run of rules, the first change
//to a file must come from a rule that matches the file's current state.  Returns 1 (yes, and logs
//which rule and file), 0 (no), or -1 on an error (logged).
//Only tag rules can change files today; other rule types must be added here when they can.
static int fRulesWouldModify(const std::string& strPUID, const fs::path& dirPath, const std::vector<const ProcRule*>& vecRules) {
    std::vector<const ProcRule*> vecModify;
    for(const ProcRule* pRule : vecRules) {
        if(pRule->bUsable && pRule->strType == "tag" && pRule->strAction == "7") {
            vecModify.push_back(pRule);
        }
    }
    if(vecModify.empty()) {
        return 0;
    }
    for(const fs::path& filePath : fListDcmFiles(dirPath)) {
        std::string strDump;
        int intExit = fRunCommand({ std::string(PRIM_DCMTK_BIN) + "/dcmdump", "+L", filePath.string() }, strDump);
        if(intExit != 0) {
            fWriteLog(strPUID + " PROC file " + filePath.filename().string() + " dcmdump failed (exit " + std::to_string(intExit) + "): " + fFirstLine(strDump), "/var/log/primal/primal.log");
            return -1;
        }
        for(const ProcRule* pRule : vecModify) {
            std::string strTagValue;
            if(!fGetTopLevelTagValue(strDump, pRule->strTagKey, strTagValue)) {
                continue;
            }
            try {
                if(pRule->pRegexCond->search(strTagValue)) {
                    fWriteLog(strPUID + " PROC " + pRule->strName + " would change " + filePath.filename().string() + " (value '" + strTagValue + "').", "/var/log/primal/primal.log");
                    return 1;
                }
            } catch(const PrimRegexError& e) {
                fWriteLog(strPUID + " PROC " + pRule->strName + " file " + filePath.filename().string() + " condition regex '" + pRule->strCond + "' failed while matching: " + e.what(), "/var/log/primal/primal.log");
                return -1;
            }
        }
    }
    return 0;
}

//Process one study.
//  1. Find the receiver from the PUID and the study in <proc_dir>/<PUID>.
//  2. Run every rule with proc_dest = 0 (all destinations) on <proc_dir>/<PUID>, in rule order.
//  3. For each destination that has its own rules (proc_dest = its conf_send_id): if one of them
//     would change a file, copy <PUID> to <PUID>.<dest> and run that destination's rules on the
//     copy.  Destination rules therefore always see the study after every all-destination change.
//vecDests is filled with the receiver's active destinations, for the send rows, and dirs with its
//directories, so fProcess can move the study to out_dir.  Returns false if the study couldn't be
//processed or any rule failed (it is then marked perror, left in proc_dir and not sent).
bool fProcessStudy(MYSQL* mconnect, const std::string& strPUID, std::vector<SendDest>& vecDests, RecDirs& dirs) {
    std::string strLogMessage;
    vecDests.clear();

    std::string strRecID = fRecIdFromPUID(strPUID);
    if(strRecID.empty()) {
        strLogMessage = strPUID + " PROC PUID does not start with a receiver number.  Cannot process.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return false;
    }
    if(!fGetRecDirs(mconnect, strRecID, strPUID, "PROC", dirs)) {
        fWriteLog(strPUID + " PROC Cannot process.", "/var/log/primal/primal.log");
        return false;
    }
    const std::string& strProcDir = dirs.strProcDir;
    if(strProcDir.empty()) {
        strLogMessage = strPUID + " PROC Receiver " + strRecID + " has no proc_dir configured.  Cannot process.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return false;
    }

    //Every study is stored in its own subdirectory named by the PUID.
    fs::path studyPath = fs::path(strProcDir) / strPUID;
    if(!fs::is_directory(studyPath)) {
        strLogMessage = strPUID + " PROC Study directory " + studyPath.string() + (fs::exists(studyPath) ? " is not a directory." : " does not exist.") + "  Cannot process.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return false;
    }

    std::vector<SendDest> vecAllDests;
    if(!fLoadDestinations(mconnect, strRecID, strPUID, vecAllDests)) {
        return false;
    }
    for(const SendDest& dest : vecAllDests) {
        if(dest.bActive) {
            vecDests.push_back(dest);
        }
    }

    //Rules from an inactive receiver aren't run; the study still moves on to sending, as before.
    std::vector<ProcRule> vecRules;
    if(dirs.strActive == "1") {
        vecRules = fLoadRules(mconnect, strRecID, strPUID);
    } else {
        strLogMessage = strPUID + " PROC Receiver " + strRecID + " is not active.  No rules applied.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }
    if(vecRules.empty()) {
        strLogMessage = strPUID + " PROC No rules to apply.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return true;
    }

    //Split the rules (already in run order) into all-destination rules and per-destination rules.
    bool bAllOK = true;
    std::vector<const ProcRule*> vecShared;
    std::map<int, std::vector<const ProcRule*>> mapDestRules;
    for(const ProcRule& rule : vecRules) {
        if(rule.intDest == 0) {
            vecShared.push_back(&rule);
            continue;
        }
        auto itDest = std::find_if(vecAllDests.begin(), vecAllDests.end(), [&](const SendDest& d) { return d.intId == rule.intDest; });
        if(itDest == vecAllDests.end()) {
            if(rule.bGlobal) {
                //A !Global! rule for a destination of some other receiver: it doesn't apply here.
                strLogMessage = strPUID + " PROC " + rule.strName + " is for destination " + std::to_string(rule.intDest) + ", which is not one of receiver " + strRecID + "'s destinations.  Skipping rule.";
            } else {
                strLogMessage = strPUID + " PROC " + rule.strName + " is for destination " + std::to_string(rule.intDest) + ", which is not one of receiver " + strRecID + "'s destinations.  Fix the rule's Destination.";
                bAllOK = false;
            }
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        } else if(!itDest->bActive) {
            strLogMessage = strPUID + " PROC " + rule.strName + " is for destination " + std::to_string(rule.intDest) + " (" + itDest->strName + "), which is not active.  Skipping rule.";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        } else {
            mapDestRules[rule.intDest].push_back(&rule);
        }
    }
    if(!bAllOK) {
        fWriteLog(strPUID + " PROC One or more rules are misconfigured; study not processed.", "/var/log/primal/primal.log");
        return false;
    }

    //Step 2: all-destination rules on the study itself.
    if(!vecShared.empty()) {
        if(!fApplyRules(strPUID, studyPath, vecShared)) {
            fWriteLog(strPUID + " PROC One or more rules failed; see the messages above.", "/var/log/primal/primal.log");
            return false;
        }
    }

    //Step 3: a copy per destination, only where that destination's rules change something.
    for(const auto& destRules : mapDestRules) {
        const int intDest = destRules.first;
        const std::string strDestLabel = "destination " + std::to_string(intDest);
        int intWould = fRulesWouldModify(strPUID, studyPath, destRules.second);
        if(intWould < 0) {
            bAllOK = false;
            continue;
        }
        if(intWould == 0) {
            fWriteLog(strPUID + " PROC No rule for " + strDestLabel + " changes any file; it is sent the shared study.", "/var/log/primal/primal.log");
            continue;
        }
        fs::path copyPath = fs::path(strProcDir) / (strPUID + "." + std::to_string(intDest));
        if(fs::exists(copyPath)) {
            fs::remove_all(copyPath);   //Left over from an earlier run of this study.
        }
        fs::copy(studyPath, copyPath, fs::copy_options::recursive);
        fWriteLog(strPUID + " PROC Copied " + studyPath.string() + " to " + copyPath.string() + " for " + strDestLabel + ".", "/var/log/primal/primal.log");
        if(!fApplyRules(strPUID, copyPath, destRules.second)) {
            bAllOK = false;
        }
    }
    if(!bAllOK) {
        fWriteLog(strPUID + " PROC One or more rules failed; see the messages above.", "/var/log/primal/primal.log");
    }
    return bAllOK;
}

void fProcess() {
    std::string strQuery, strLogMessage, strPUID, strPservername, strThisServerName;

    MYSQL *mconnect;
    MYSQL_ROW row;
    MYSQL_RES *result;

    mconnect = connectMainDB("", "PROC");
    if (!mconnect) {
        return;
    }

    strThisServerName = exec("hostname");
    if (!strThisServerName.empty() && strThisServerName.back() == '\n')
        strThisServerName.pop_back();

    strLogMessage="Starting the processing thread.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    while(1) {
        //Only this server's studies: their files are in this server's proc_dir.
        strQuery = "SELECT puid, servername FROM process WHERE complete = 0 AND servername = '" + strThisServerName + "';";
        mysql_query(mconnect, strQuery.c_str());
        if(*mysql_error(mconnect)) {
            strLogMessage="PROC SQL Error: ";
            strLogMessage+=mysql_error(mconnect);
            strLogMessage+="\nQuery: " + strQuery + "\n";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        }
        result = mysql_store_result(mconnect);
        if(result) {
            //Copy the rows out first: fProcessStudy runs its own queries on this connection.
            std::vector<std::pair<std::string, std::string>> vecStudies;
            while((row = mysql_fetch_row(result))) {
                vecStudies.emplace_back(fRowStr(row, 0), fRowStr(row, 1));
            }
            mysql_free_result(result);
            result = NULL;

            for(const auto& study : vecStudies) {
                strPUID = study.first;
                strPservername = study.second;
                strLogMessage = strPUID + " PROC Processing PUID: " + strPUID;
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");

                bool bOK = false;
                std::vector<SendDest> vecDests;
                RecDirs dirs;
                try {
                    bOK = fProcessStudy(mconnect, strPUID, vecDests, dirs);
                    //Processed: move the study and any per-destination copies to out_dir, where
                    //fSend picks them up.  If that fails the study stays in proc_dir, unsent.
                    if(bOK) {
                        if(dirs.strOutDir.empty()) {
                            fWriteLog(strPUID + " PROC Receiver has no out_dir configured.  Cannot hand the study to sending.", "/var/log/primal/primal.log");
                            bOK = false;
                        } else {
                            bOK = fMoveStudyDirs(mconnect, strPUID, strPservername, dirs.strProcDir, dirs.strOutDir, "PROC");
                        }
                    }
                } catch(const std::exception& e) {
                    //e.g. a filesystem error while scanning, copying or moving the study directory.
                    strLogMessage = strPUID + " PROC Error while processing: " + e.what();
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    bOK = false;
                }
                if(bOK) {
                    strLogMessage = strPUID + " PROC Processing done, ending processing.";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    fProcQuery(mconnect, "UPDATE process SET complete=1, tendproc=NOW() WHERE PUID=\"" + strPUID + "\" AND servername=\"" + strPservername + "\" limit 1;");
                    //One send row per active destination of the receiver.  fSend sends each from
                    //<out_dir>/<PUID>.<dest> if processing made a copy for it, else <out_dir>/<PUID>.
                    if(vecDests.empty()) {
                        fWriteLog(strPUID + " PROC Receiver has no active destinations; nothing queued to send.", "/var/log/primal/primal.log");
                    }
                    for(const SendDest& dest : vecDests) {
                        //slocation: the folder this destination gets, i.e. its own copy if processing made one.
                        fs::path sendPath = fs::path(dirs.strOutDir) / (strPUID + "." + std::to_string(dest.intId));
                        if(!fs::is_directory(sendPath)) {
                            sendPath = fs::path(dirs.strOutDir) / strPUID;
                        }
                        fProcQuery(mconnect, "INSERT INTO send SET puid=\"" + strPUID + "\", servername=\"" + strPservername + "\", tdestnum=" + std::to_string(dest.intId)
                                             + ", tdest=\"" + fSqlEscape(mconnect, dest.strName) + "\", slocation=\"" + fSqlEscape(mconnect, sendPath.string())
                                             + "\", tstartsend=NOW(), complete=0;");
                        fWriteLog(strPUID + " PROC Queued for sending to destination " + std::to_string(dest.intId) + " (" + dest.strName + ") from " + sendPath.string() + ".", "/var/log/primal/primal.log");
                    }
                } else {
                    //Mark it finished with an error so it isn't retried every second, and don't send it.
                    strLogMessage = strPUID + " PROC Processing failed; study not sent.";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    fProcQuery(mconnect, "UPDATE process SET complete=1, perror=1, tendproc=NOW() WHERE PUID=\"" + strPUID + "\" AND servername=\"" + strPservername + "\" limit 1;");
                }
            }
        }
        if(do_shutdown) {
            mysql_close(mconnect);
            mysql_thread_end();
            return;
        }
        std::this_thread::sleep_for(std::chrono::seconds(1));
    }
}

//The folder fSend sends from for one destination: <out_dir>/<PUID>.<dest> if processing made a
//copy for that destination, otherwise <out_dir>/<PUID>.  Returns "" (and logs why) if neither exists.
static std::string fSendDir(MYSQL* mconnect, const std::string& strPUID, const std::string& strDestNum) {
    RecDirs dirs;
    std::string strRecID = fRecIdFromPUID(strPUID);
    if(strRecID.empty()) {
        fWriteLog(strPUID + " SEND  PUID does not start with a receiver number.  Not sending.", "/var/log/primal/primal.log");
        return std::string();
    }
    if(!fGetRecDirs(mconnect, strRecID, strPUID, "SEND ", dirs) || dirs.strOutDir.empty()) {
        fWriteLog(strPUID + " SEND  No out_dir for receiver " + strRecID + ".  Not sending.", "/var/log/primal/primal.log");
        return std::string();
    }
    fs::path copyPath = fs::path(dirs.strOutDir) / (strPUID + "." + strDestNum);
    if(fs::is_directory(copyPath)) {
        return copyPath.string();
    }
    fs::path studyPath = fs::path(dirs.strOutDir) / strPUID;
    if(fs::is_directory(studyPath)) {
        return studyPath.string();
    }
    fWriteLog(strPUID + " SEND  Study directory " + studyPath.string() + " does not exist.  Not sending.", "/var/log/primal/primal.log");
    return std::string();
}

//After a send finishes: if it was the study's last pending send, move <out_dir>/<PUID> and any
//<out_dir>/<PUID>.<dest> copies into the receiver's sent_dir (and update image.ilocation).
//Otherwise leave them for the remaining sends.
static void fMoveStudyToSent(MYSQL* mconnect, const std::string& strPUID, const std::string& strServerName) {
    std::string strQuery = "SELECT COUNT(*) FROM send WHERE puid = \"" + strPUID + "\" AND servername = \"" + strServerName + "\" AND complete = 0;";
    mysql_query(mconnect, strQuery.c_str());
    if(*mysql_error(mconnect)) {
        fWriteLog(strPUID + " SEND  SQL Error: " + std::string(mysql_error(mconnect)) + "\nQuery: " + strQuery + "\n", "/var/log/primal/primal.log");
        return;
    }
    long lngPending = 0;
    MYSQL_RES* result = mysql_store_result(mconnect);
    if(result) {
        MYSQL_ROW row = mysql_fetch_row(result);
        if(row) {
            lngPending = std::atol(fRowStr(row, 0).c_str());
        }
        mysql_free_result(result);
    }
    if(lngPending > 0) {
        fWriteLog(strPUID + " SEND  " + std::to_string(lngPending) + " send(s) still pending; leaving the study in place.", "/var/log/primal/primal.log");
        return;
    }

    RecDirs dirs;
    std::string strRecID = fRecIdFromPUID(strPUID);
    if(strRecID.empty() || !fGetRecDirs(mconnect, strRecID, strPUID, "SEND ", dirs)) {
        return;
    }
    if(dirs.strOutDir.empty() || dirs.strSentDir.empty()) {
        fWriteLog(strPUID + " SEND  Receiver " + strRecID + " needs both out_dir and sent_dir to move the study after sending.", "/var/log/primal/primal.log");
        return;
    }
    fMoveStudyDirs(mconnect, strPUID, strServerName, dirs.strOutDir, dirs.strSentDir, "SEND ");
}

void fSend() {
    std::string strRecNum, strAET, strFileExt, strHostName, strDateTime, strFullPath, strCmd, strSendType, strPrimalID, strReturn, strDate;
    std::string strLogMessage, strCMD, strID, strPUID, strServerName, strDestNum, strDest, strOrg, strStartSend, strEndSend, strImages, strError, strRetry, strComplete, strSendEncrypt, strSendCompress, strSendTimeout;
    std::string strQuery, strQuery2, strQuery3, strQuery4, strLocation, strSendPort, strSendHIP, strSendAEC, strSendAET, strStatus, strFKey, strFIV;
    std::string strSendOrder, strSendPass, strSendRetry, strSendCompression, strSendTimeOut, strSendOrg, strSendName, strRecId, strSendArcDir;
    std::string strSendActive, strSendUser, strMPID, strAccn, strQuery5, strMPAccn, strNewAccn, strTime, strDestLocation, strStudyID, strFileName, strFileName2;

    int intNumRows, intStartSec, intNowSec, intDateCheck, intLC, intDone, intSend=0;

    MYSQL *mconnect;
    MYSQL *mconnect2;
    ReadDBConfFile();

    /*
    strLogMessage="mainDB.DBTYPE = " + mainDB.DBTYPE;
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    strLogMessage="mainDB.DBNAME = " + mainDB.DBNAME;
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    strLogMessage="mainDB.DBUSER = " + mainDB.DBUSER;
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    strLogMessage="mainDB.DBHOST = " + mainDB.DBHOST;
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    strLogMessage="mainDB.intDBPORT = " + std::to_string(mainDB.intDBPORT);
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    */

    MYSQL_ROW row;
    MYSQL_ROW row2;
    MYSQL_ROW row3;
    MYSQL_ROW row4;
    MYSQL_ROW row5;

    MYSQL_RES *result;
    MYSQL_RES *result2;
    MYSQL_RES *result3;
    MYSQL_RES *result4;
    MYSQL_RES *result5;

    strLogMessage="Starting the send thread.";
    fWriteLog(strLogMessage, "/var/log/primal/primal.log");

    mconnect=mysql_init(NULL);
    mysql_options(mconnect,MYSQL_OPT_RECONNECT,"1");
    if (!mconnect) {
        strLogMessage="SEND  MySQL Initilization failed.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return;
    }
    intLC=0;
    intDone=0;
    mconnect=mysql_real_connect(mconnect, mainDB.DBHOST.c_str(), mainDB.DBUSER.c_str(), mainDB.DBPASS.c_str(), mainDB.DBNAME.c_str(), mainDB.intDBPORT,NULL,0);
    while ((intLC <= 5)  && (intDone = 0)) {
        if (!mconnect) {
            if(intLC <= 5) {
                strLogMessage="SEND  MySQL connection failed.  'Trying again...";
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            } else {
                strLogMessage="SEND  MySQL connection failed.  'Out of retries!";
                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                return;
            }
            std::this_thread::sleep_for (std::chrono::seconds(3));
            mconnect=mysql_real_connect(mconnect, mainDB.DBHOST.c_str(), mainDB.DBUSER.c_str(), mainDB.DBPASS.c_str(), mainDB.DBNAME.c_str(), mainDB.intDBPORT,NULL,0);
        } else {
            intDone=1;
        }
        intLC++;
    }
    mconnect2=mysql_init(NULL);
    mysql_options(mconnect2,MYSQL_OPT_RECONNECT,"1");
    if (!mconnect2) {
        strLogMessage="SEND  MySQL 2nd Initilization failed.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return;
    }
    mconnect2=mysql_real_connect(mconnect2, mainDB.DBHOST.c_str(), mainDB.DBUSER.c_str(), mainDB.DBPASS.c_str(), "mirth_primal", mainDB.intDBPORT,NULL,0);
    if (!mconnect2) {
        strLogMessage="SEND  MySQL 2nd connection failed.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        return;
    }

    strRecNum = "1";

    intLC=1;
    while (1) {
        //HL7 branch
        strQuery = "SELECT send.id, send.puid, send.servername, send.tdestnum, send.tdest, send.tstartsend, send.complete FROM send WHERE send.complete > 4;";
        mysql_query(mconnect, strQuery.c_str());
        if(*mysql_error(mconnect)) {
            strLogMessage="SEND  SQL Error: ";
            strLogMessage+=mysql_error(mconnect);
            strLogMessage+="strQuery = " + strQuery + ".";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        }
        result = mysql_store_result(mconnect);
        if(result) {
            intNumRows = mysql_num_rows(result);
            if(intNumRows > 0) {
                while ((row = mysql_fetch_row(result))) {
                    strID = row[0];
                    strPUID = row[1];
                    strServerName = row[2];
                    strDestNum = row[3];
                    strDest = row[4];
                    strStartSend = row[5];
                    strComplete = row[6];
                    strQuery = "SELECT studyID FROM study_puid WHERE puid = \"" + strPUID + "\";";
                    mysql_query(mconnect, strQuery.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery = " + strQuery + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result2 = mysql_store_result(mconnect);
                    if(result2) {
                        intNumRows = mysql_num_rows(result2);
                        if(intNumRows > 0) {
                            while ((row2 = mysql_fetch_row(result2))) {
                                strStudyID = row2[0];
                            }
                        }
                    }
                    strQuery = "SELECT AccessionNum, org FROM study WHERE studyID = \"" + strStudyID + "\";";
                    mysql_query(mconnect, strQuery.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery = " + strQuery + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result3 = mysql_store_result(mconnect);
                    if(result3) {
                        intNumRows = mysql_num_rows(result3);
                        if(intNumRows > 0) {
                            while ((row3 = mysql_fetch_row(result3))) {
                                strAccn = row3[0];
                                strOrg = row3[1];
                            }
                        }
                    }
                    strLogMessage = strPUID + " SEND  Processing send for " + strAccn + ".";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    if(strAccn.size() > 3) {
                        strNewAccn = strAccn.substr(0, strAccn.size()-3);
                    }
                    strCMD = "date +\%s -d \"" + strStartSend + "\"";
                    strDate = exec(strCMD.c_str());
                    intDateCheck = !strDate.empty() && std::all_of(strDate.begin(), strDate.end(), ::isdigit);
                    if (intDateCheck == 0) {
                        intStartSec = stoi(strDate.c_str());
                    } else {
                        strLogMessage = strPUID + " SEND  WARN: Unable to determine start time.  Skipping...";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        continue;
                    }
                    //intStartSec = stoi(exec(strCMD.c_str()));
                    strCMD = "date +\%s";
                    intNowSec = stoi(exec(strCMD.c_str()));
                    strTime = fSecToTime(intNowSec - intStartSec);
                    if(intLC == 100) {
                        //Limit log message to every 5 minutes or whatever 100 loops adds up to.
                        strLogMessage = strPUID + " SEND  Found " + strAccn + " truncated to " + strNewAccn + ", has been waiting to send for " + strTime + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    strQuery5="SELECT * FROM rec WHERE accn = '" + strNewAccn + "' AND send_status=0 ORDER BY rec_date DESC;";
                    mysql_query(mconnect2, strQuery5.c_str());
                    if(*mysql_error(mconnect2)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery5 = " + strQuery5 + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result5 = mysql_store_result(mconnect2);
                    if(result5) {
                        intNumRows = mysql_num_rows(result5);
                        if(intNumRows > 0) {
                            while ((row5 = mysql_fetch_row(result5))) {
                                //We have an unsent match in primal and mirth_primal.  Let's send it.
                                strMPID = row5[0];
                                strMPAccn = row5[2];
                                strLogMessage = strPUID + " SEND  Found " + strMPAccn + " HL7 message.  Sending...";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                intSend=1;
                            }
                        } else {
                            //Need to see if it's older than 3 days.
                            //strCMD = "date +\%s -d \"" + strStartSend + "\"";
                            //intStartSec = stoi(exec(strCMD.c_str()));
                            //strCMD = "date +\%s";
                            //intNowSec = stoi(exec(strCMD.c_str()));
                            if ((intNowSec - intStartSec) > 432000) {
                                strLogMessage = strPUID + " SEND  " + strAccn + " has been waiting to send for more than 5 days.  Let's send";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                intSend = 2;
                            }
                            if (strComplete == "6") {
                                strLogMessage = strPUID + " SEND  " + strAccn + " has been manually queued to send.  Let's send";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                intSend = 3;
                            }
                        }
                        if(intSend > 0) {
                            strQuery2="SELECT * FROM conf_send WHERE conf_send_id = " + strDestNum + " limit 1;";
                            mysql_query(mconnect, strQuery2.c_str());
                            if(*mysql_error(mconnect)) {
                                strLogMessage="SEND  SQL Error: ";
                                strLogMessage+=mysql_error(mconnect);
                                strLogMessage+="strQuery2 = " + strQuery2 + ".";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                            result2 = mysql_store_result(mconnect);
                            if(result2) {
                                intNumRows = mysql_num_rows(result2);
                                if(intNumRows > 0) {
                                    while ((row2 = mysql_fetch_row(result2))) {
                                        strRecId = row2[1];
                                        strSendName = row2[2];
                                        strSendOrg = row2[3];
                                        strSendAET = row2[4];
                                        strSendAEC = row2[5];
                                        strSendHIP = row2[6];
                                        strSendType = row2[7];
                                        strSendPort = row2[8];
                                        strSendTimeOut = row2[9];
                                        strSendCompression = row2[10];
                                        strSendRetry = row2[11];
                                        strSendUser = row2[12];
                                        strSendPass = row2[13];
                                        strSendOrder = row2[14];
                                        strSendActive = row2[15];
                                        strLogMessage = strPUID + " SEND  " + strAccn + " Sending to AET " + strSendAET;
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    }
                                    //mysql_free_result(result2);
                                } else {
                                    strLogMessage = strPUID + " SEND  " + strAccn + " No destination found.  Not sending.";
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    continue;
                                }
                            } else {
                                strLogMessage = strPUID + " SEND  " + strAccn + " No results found for destination query.  Not sending.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                continue;                               
                            }
                            if(strSendActive == "0") {
                                strLogMessage = strPUID + " SEND  " + strAccn + " " + strSendName + " is not active.  Not sending.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                continue;
                            }
                            if(strRecId.empty()) {
                                strLogMessage = strPUID + " SEND  " + strAccn + " No receiving configuration assigned.  Not sending.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                continue;
                            }
                            strQuery3 = "SELECT DISTINCT ilocation FROM image WHERE puid = '" + strPUID + "';";
                            mysql_query(mconnect, strQuery3.c_str());
                            if(*mysql_error(mconnect)) {
                                strLogMessage="SEND  SQL Error: ";
                                strLogMessage+=mysql_error(mconnect);
                                strLogMessage+="strQuery3 = " + strQuery3 + ".";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                            result3 = mysql_store_result(mconnect);
                            if(result3) {
                                intNumRows = mysql_num_rows(result3);
                                if(intNumRows > 0) {
                                    while ((row3 = mysql_fetch_row(result3))) {
                                        strLocation = row3[0];
                                    }
                                    if(strcmp(strOrg.c_str(), strSendOrg.c_str()) != 0) {
                                        strLogMessage = strPUID + " SEND  " + strAccn + " is not for this organization.  Not sending.";
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    } else {
                                        //Now we have all the info we need to send.  Let's build the command.  We need to do this for each ilocation.
                                        strLogMessage = strPUID + " SEND  Sending " + strAccn + " to " + strSendHIP + " at location " + strLocation + ".";
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        fWriteLog(strLogMessage, "/var/log/primal/prim_server_out.log");
                                        strCMD = "dcmsend -ll debug -aet " + strSendAET + " -aec " + strSendAEC + " " + strSendHIP + " " + strSendPort + " " + strLocation + "/*.dcm >> /var/log/primal/prim_server_out.log 2>&1";
                                        //fWriteLog(strCMD, "/var/log/primal/primal.log");
                                        strStatus = exec(strCMD.c_str());
                                        strLogMessage = strPUID + " SEND  Finished sending " + strAccn + " to " + strSendHIP + ".";
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        strQuery4 = "UPDATE send SET complete = 1, tendsend = NOW() WHERE id = '" + strID + "';";
                                        mysql_query(mconnect, strQuery4.c_str());
                                        if(*mysql_error(mconnect)) {
                                            strLogMessage="SEND  SQL Error: ";
                                            strLogMessage+=mysql_error(mconnect);
                                            strLogMessage+="strQuery3 = " + strQuery4 + ".";
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        }
                                        strQuery4 = "DELETE FROM send WHERE puid = \"" + strPUID + "\" AND tdest = \"0\" limit 1;";
                                        mysql_query(mconnect, strQuery4.c_str());
                                        if(*mysql_error(mconnect)) {
                                            strLogMessage="SEND  SQL Error: ";
                                            strLogMessage+=mysql_error(mconnect);
                                            strLogMessage+="strQuery3 = " + strQuery4 + ".";
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        }
                                        //fWriteLog(strQuery4, "/var/log/primal/primal.log");
                                        strQuery4 = "UPDATE rec SET send_status = 1 WHERE id = '" + strMPID + "';";
                                        mysql_query(mconnect2, strQuery4.c_str());
                                        if(*mysql_error(mconnect2)) {
                                            strLogMessage="SEND  SQL Error: ";
                                            strLogMessage+=mysql_error(mconnect2);
                                            strLogMessage+="strQuery4 = " + strQuery4 + ".";
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        }
                                        //fWriteLog(strQuery4, "/var/log/primal/primal.log");
                                        strQuery = "SELECT sent_directory FROM conf_rec WHERE conf_rec_id = " + strRecId + " limit 1;";
                                        mysql_query(mconnect, strQuery.c_str());
                                        if(*mysql_error(mconnect)) {
                                            strLogMessage="SEND  SQL Error: ";
                                            strLogMessage+=mysql_error(mconnect);
                                            strLogMessage+="strQuery = " + strQuery + ".";
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        }
                                        result4 = mysql_store_result(mconnect);
                                        if(result4) {
                                            intNumRows = mysql_num_rows(result4);
                                            if(intNumRows > 0) {
                                                while ((row4 = mysql_fetch_row(result4))) {
                                                    strDestLocation = row4[0];
                                                    const char* source_dir = strLocation.c_str();
                                                    const char* destination_dir = strDestLocation.c_str();
                                                    if (std::rename(source_dir, destination_dir) != 0) {
                                                        strLogMessage = "Failed to move directory";
                                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                                    } else {
                                                        strLogMessage = "Successfully moved " + std::string(source_dir) + " directory to " + std::string(destination_dir) + ".";
                                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                                    }
                                                }
                                            }
                                        }
                                        //Need to move study to sent directory
                                    }
                                } else {
                                    strLogMessage = strPUID + " SEND  " + strAccn + " No images found.  Not sending.";
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                }
                            } else {
                                strLogMessage = strPUID + " SEND  " + strAccn + " No results found for image query.  Not sending.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                continue;
                            }
                        }
                    }

                    strLogMessage = strPUID + " SEND  Send processing complete.";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                }
            }
        }
        //Regular branch
        strQuery = "SELECT id, puid, servername, tdestnum, tdest, tstartsend, complete, slocation FROM send WHERE complete = 0;";
        mysql_query(mconnect, strQuery.c_str());
        if(*mysql_error(mconnect)) {
            strLogMessage="SEND  SQL Error: ";
            strLogMessage+=mysql_error(mconnect);
            strLogMessage+="strQuery = " + strQuery + ".";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        }
        result = mysql_store_result(mconnect);
        if(result) {
            intNumRows = mysql_num_rows(result);
            if(intNumRows > 0) {
                while ((row = mysql_fetch_row(result))) {
                    strID = row[0];
                    strPUID = row[1];
                    strServerName = row[2];
                    strDestNum = row[3];
                    strDest = row[4];
                    strStartSend = row[5];
                    strComplete = row[6];
                    strQuery = "SELECT studyID FROM study_puid WHERE puid = \"" + strPUID + "\";";
                    mysql_query(mconnect, strQuery.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery = " + strQuery + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result2 = mysql_store_result(mconnect);
                    if(result2) {
                        intNumRows = mysql_num_rows(result2);
                        if(intNumRows > 0) {
                            while ((row2 = mysql_fetch_row(result2))) {
                                strStudyID = row2[0];
                            }
                        }
                    }
                    strQuery = "SELECT AccessionNum, org FROM study WHERE studyID = \"" + strStudyID + "\";";
                    mysql_query(mconnect, strQuery.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery = " + strQuery + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result3 = mysql_store_result(mconnect);
                    if(result3) {
                        intNumRows = mysql_num_rows(result3);
                        if(intNumRows > 0) {
                            while ((row3 = mysql_fetch_row(result3))) {
                                strAccn = row3[0];
                                strOrg = row3[1];
                            }
                        }
                    }

                    strLogMessage = strPUID + " SEND  Processing send for " + strAccn + ".";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    if(strAccn.size() > 3) {
                        strNewAccn = strAccn.substr(0, strAccn.size()-3);
                    }
                    strCMD = "date +\%s -d \"" + strStartSend + "\"";
                    strQuery2="SELECT * FROM conf_send WHERE conf_send_id = " + strDestNum + " limit 1;";
                    mysql_query(mconnect, strQuery2.c_str());
                    if(*mysql_error(mconnect)) {
                        strLogMessage="SEND  SQL Error: ";
                        strLogMessage+=mysql_error(mconnect);
                        strLogMessage+="strQuery2 = " + strQuery2 + ".";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    result2 = mysql_store_result(mconnect);
                    if(result2) {
                        intNumRows = mysql_num_rows(result2);
                        if(intNumRows > 0) {
                            while ((row2 = mysql_fetch_row(result2))) {
                                strRecId = row2[1];
                                strSendName = row2[2];
                                strSendOrg = row2[3];
                                strSendAET = row2[4];
                                strSendAEC = row2[5];
                                strSendHIP = row2[6];
                                strSendType = row2[7];
                                strSendArcDir = row2[8];
                                strSendPort = row2[9];
                                strSendTimeOut = row2[10];
                                strSendCompression = row2[11];
                                strSendRetry = row2[12];
                                strSendUser = row2[13];
                                strSendPass = row2[14];
                                strSendOrder = row2[15];
                                strSendEncrypt = row2[16];
                                strSendActive = row2[17];
                                strLogMessage = strPUID + " SEND  " + strAccn + " Sending to AET " + strSendAET;
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                            //mysql_free_result(result2);
                        } else {
                            strLogMessage = strPUID + " SEND  " + strAccn + " No destination found.  Not sending.";
                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            continue;
                        }
                    } else {
                        strLogMessage = strPUID + " SEND  " + strAccn + " No results found for destination query.  Not sending.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        continue;                               
                    }
                    if(strSendActive == "0") {
                        strLogMessage = strPUID + " SEND  " + strAccn + " " + strSendName + " is not active.  Not sending.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        continue;
                    }
                    if(strRecId.empty()) {
                        strLogMessage = strPUID + " SEND  " + strAccn + " No receiving configuration assigned.  Not sending.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                        continue;
                    }
                    //Send from the folder recorded for this destination (send.slocation).  Rows without
                    //one (queued before slocation existed, or by resend.php) use the study's folder in
                    //out_dir: the copy processing made for this destination (<PUID>.<dest>) if there
                    //is one, otherwise <PUID>.
                    {
                        const std::string strSLocation = fRowStr(row, 7);
                        if(!strSLocation.empty() && fs::is_directory(strSLocation)) {
                            strLocation = strSLocation;
                        } else {
                            if(!strSLocation.empty()) {
                                fWriteLog(strPUID + " SEND  slocation " + strSLocation + " does not exist; looking for the study in out_dir.", "/var/log/primal/primal.log");
                            }
                            strLocation = fSendDir(mconnect, strPUID, strDestNum);
                        }
                    }
                    if(!strLocation.empty()) {
                        {
                            if(strSendType == "1") {
                                //Dicom type.  Studies in temporary storage are plaintext .dcm, but a
                                //study may also contain file_crypto-encrypted files (e.g. retrieved
                                //from the archive).  Detect any encrypted files by their container
                                //header and decrypt them to plaintext .dcm before sending; plaintext
                                //files are sent as-is.
                                std::vector<fs::path> vecEnc;
                                for (const auto& entry : fs::directory_iterator(strLocation)) {
                                    if (entry.is_regular_file() && isFileCryptoContainer(entry.path().string()))
                                        vecEnc.push_back(entry.path());
                                }
                                std::vector<fs::path> vecTempDec;
                                bool bSendOk = true;
                                if (!vecEnc.empty()) {
                                    //Decrypt with the master key from the configured DB (fail closed).
                                    try {
                                        MasterKeyDbConfig mkCfg;
                                        mkCfg.host       = mainDB.DBHOST;
                                        mkCfg.port       = mainDB.intDBPORT;
                                        mkCfg.user       = mainDB.DBUSER;
                                        mkCfg.password   = mainDB.DBPASS;
                                        mkCfg.schema     = mainDB.DBNAME;
                                        mkCfg.requireTls = !(mainDB.DBHOST == "localhost" || mainDB.DBHOST == "127.0.0.1");
                                        MasterKeySession mkSession(mkCfg);
                                        for (const auto& enc : vecEnc) {
                                            std::string strDec = mkSession.decryptFile(enc.string());  //strips .enc -> plaintext
                                            vecTempDec.push_back(fs::path(strDec));
                                            strLogMessage = strPUID + " SEND  Decrypted " + enc.filename().string() + " for sending.";
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                        }
                                    } catch (const std::exception& e) {
                                        bSendOk = false;
                                        strLogMessage = strPUID + " SEND  ERROR: decrypt-before-send failed: " + std::string(e.what());
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    }
                                }
                                if (bSendOk) {
                                    strLogMessage = strPUID + " SEND  Sending " + strAccn + " to " + strSendHIP + " at location " + strLocation + ".";
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    fWriteLog(strLogMessage, "/var/log/primal/prim_server_out.log");
                                    strCMD = "dcmsend -ll debug -aet " + strSendAET + " -aec " + strSendAEC + " " + strSendHIP + " " + strSendPort + " " + strLocation + "/*.dcm >> /var/log/primal/prim_server_out.log 2>&1";
                                    strStatus = exec(strCMD.c_str());
                                } else {
                                    strLogMessage = strPUID + " SEND  ERROR: send aborted; could not decrypt all files (fail closed).";
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                }
                                //Remove any temporary plaintext we created, leaving the .enc originals.
                                for (const auto& p : vecTempDec) {
                                    std::error_code ec;
                                    fs::remove(p, ec);
                                }
                            } else if (strSendType == "2") {
                                //SCP type
                                strLogMessage = strPUID + " SEND  Not implemented yet.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            } else if (strSendType == "3") {
                                //FTP type
                                strLogMessage = strPUID + " SEND  Not implemented yet.";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            } else if (strSendType == "4") {
                                //Archive type: encrypt the study with file_crypto, then copy the
                                //encrypted copy to the configured archive directory (send_arc_dir).
                                //The original study at strLocation is left untouched for the normal
                                //post-send flow (move to sent_directory).
                                strLogMessage = strPUID + " SEND  Archiving " + strAccn + " (encrypting with file_crypto) to " + strSendArcDir + ".";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                try {
                                    //Master key is fetched from the configured DB (config table, conf_name='MK').
                                    //For the separate-host design, point mkCfg.host at the dedicated MK host
                                    //(e.g. dc2primal02), supply a least-privilege account, and set an
                                    //expectedHostUuid; TLS is auto-enabled for any non-local host below.
                                    MasterKeyDbConfig mkCfg;
                                    mkCfg.host       = mainDB.DBHOST;
                                    mkCfg.port       = mainDB.intDBPORT;
                                    mkCfg.user       = mainDB.DBUSER;
                                    mkCfg.password   = mainDB.DBPASS;
                                    mkCfg.schema     = mainDB.DBNAME;
                                    mkCfg.requireTls = !(mainDB.DBHOST == "localhost" || mainDB.DBHOST == "127.0.0.1");
                                    MasterKeySession mkSession(mkCfg);  //fetch MK once; throws (fails closed) on any problem

                                    //Encrypt each study file in place -> <file>.enc.  Fail closed: if any
                                    //file fails to encrypt, do not copy anything to the archive.
                                    std::vector<fs::path> vecEnc;
                                    bool bAllEnc = true;
                                    for (const auto& entry : fs::directory_iterator(strLocation)) {
                                        if (!entry.is_regular_file()) continue;
                                        if (entry.path().extension() == ".enc") continue;
                                        try {
                                            std::string strEnc = mkSession.encryptFile(entry.path().string());
                                            vecEnc.push_back(fs::path(strEnc));
                                        } catch (const std::exception& e) {
                                            bAllEnc = false;
                                            strLogMessage = strPUID + " SEND  ERROR: file_crypto encryption failed for " + entry.path().filename().string() + ": " + e.what();
                                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                            break;
                                        }
                                    }

                                    if (bAllEnc) {
                                        //Copy the encrypted study to the configured archive directory.
                                        fs::path archivePath = fs::path(strSendArcDir) / fs::path(strLocation).filename();
                                        fs::create_directories(archivePath);
                                        for (const auto& encFile : vecEnc) {
                                            fs::copy_file(encFile, archivePath / encFile.filename(), fs::copy_options::overwrite_existing);
                                        }
                                        strLogMessage = strPUID + " SEND  Archived " + std::to_string(vecEnc.size()) + " encrypted file(s) to " + archivePath.string() + ".";
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    } else {
                                        strLogMessage = strPUID + " SEND  ERROR: archive aborted; nothing copied (fail closed).";
                                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                    }

                                    //Remove the .enc temporaries from the working location, leaving the
                                    //original .dcm files for the normal post-send flow.
                                    for (const auto& encFile : vecEnc) {
                                        std::error_code ec;
                                        fs::remove(encFile, ec);
                                    }
                                } catch (const std::exception& e) {
                                    //Master key unavailable, host identity/TLS check failed, etc.  Fail closed.
                                    strLogMessage = strPUID + " SEND  ERROR: archive encryption aborted (master key unavailable?): " + e.what();
                                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                                }
                            }
                            strLogMessage = strPUID + " SEND  Finished sending " + strAccn + " to " + strSendHIP + ".";
                            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            strQuery4 = "UPDATE send SET complete = 1, tendsend = NOW() WHERE id = '" + strID + "';";
                            mysql_query(mconnect, strQuery4.c_str());
                            if(*mysql_error(mconnect)) {
                                strLogMessage="SEND  SQL Error: ";
                                strLogMessage+=mysql_error(mconnect);
                                strLogMessage+="strQuery3 = " + strQuery4 + ".";
                                fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                            }
                            //Move the study (and any per-destination copies) to sent_dir, but only
                            //once every destination's send for it has finished.
                            fMoveStudyToSent(mconnect, strPUID, strServerName);
                        }
                    } else {
                        strLogMessage = strPUID + " SEND  " + strAccn + " Study folder not found (see above).  Not sending.";
                        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                    }
                    strLogMessage = strPUID + " SEND  Send processing complete.";
                    fWriteLog(strLogMessage, "/var/log/primal/primal.log");
                }
            }
        }
        mysql_free_result(result);
        if(do_shutdown) {
            mysql_library_end();
            return;
        }
        intSend=0;
        if(intLC == 100) {
            strLogMessage = "SEND  Sleeping for 5 minutes.";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        }
        std::this_thread::sleep_for (std::chrono::seconds(3));
        if(intLC > 99) {
            intLC=1;
        } else {
            intLC++;
        }
    }

    mysql_thread_end();
    return;
}

void signal_handler(int signal) {
    std::cout << "Rereading configuration files." << std::endl;
    //Need to reload configuration files
    mainDB.DBHOST.clear();
    mainDB.DBUSER.clear();
    mainDB.DBPASS.clear();
    mainDB.DBNAME.clear();
    mainDB.intDBPORT=0;
    ReadDBConfFile();
 
    std::cout << signal << std::endl;
    return;
}

void signal_handler2([[maybe_unused]] int signal) {
    do_shutdown = 1;
    shutdown_requested = true;
    const char str[] = "received signal\n";
    write(STDERR_FILENO, str, sizeof(str) - 1);

}

int main(int argc, char* argv[]) {
    std::string strLogMessage;
    int intConf_proc_id = 0;

    {
        struct sigaction action;
        action.sa_handler = signal_handler2;
        sigemptyset(&action.sa_mask);
        action.sa_flags = 0;
        sigaction(SIGINT, &action, NULL);
    }

    if(argc > 1 && std::string(argv[1]) == "-tc") {
        try {
            intConf_proc_id = std::stoi(argv[2]);
        } catch(...) {
            strLogMessage = "Invalid configuration process ID provided for test condition mode.";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            return 1;
        }
        strLogMessage = "Starting prim_server version " + strVersionNum + " in test condition mode.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        fRuleTagTest(intConf_proc_id);
        strLogMessage = "Finished running prim_server version " + strVersionNum + " in test condition mode.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");

        return 0;
    } else if(argc > 1 && std::string(argv[1]) == "-ta") {
        try {
            intConf_proc_id = std::stoi(argv[2]);
        } catch(...) {
            strLogMessage = "Invalid configuration process ID provided for test action mode.";
            fWriteLog(strLogMessage, "/var/log/primal/primal.log");
            return 1;
        }
        strLogMessage = "Starting prim_server version " + strVersionNum + " in test action mode.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
        fRuleTagTest(intConf_proc_id);
        strLogMessage = "Finished running prim_server version " + strVersionNum + " in test action mode.";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");

        return 0;
    } else {
        strLogMessage = "Starting prim_server version " + strVersionNum + ".";
        fWriteLog(strLogMessage, "/var/log/primal/primal.log");
    }

    mysql_library_init(0, NULL, NULL);
    
    fStartReceivers();
    //DCMTK will get the DICOM, just need to start working on it when it's done.
    std::thread receive(fEndReceive);
    std::thread process(fProcess);
    std::thread send(fSend);

    while( !do_shutdown ) {
        std::this_thread::sleep_for(std::chrono::seconds(3));
    }

    fRecShutdown();
    receive.join();
    process.join();
    send.join();

    mysql_library_end();
    return 0;
}
